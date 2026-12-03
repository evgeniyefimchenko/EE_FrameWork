<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\Hook;
use classes\system\SysClass;
use classes\system\Users;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep each rebuild and its completion atomic
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', ['test-root:']);
$root = realpath($options['test-root'] ?? '');
if (!isset($options['test-root']) || !$root || !is_file($root . '/inc/configuration.php')) {
    fwrite(STDERR, "Usage: php lifecycle-queue.php --test-root=/path/to/installed/test-copy\n");
    exit(2);
}
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
require_once $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();
require_once $root . '/app/admin/models/ModelPropertyLifecycle.php';

function expectQueue(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = SafeMySQL::gi();
$worker = new ModelPropertyLifecycle();
$db->query('START TRANSACTION');
try {
    $name = 'lifecycle-test-' . bin2hex(random_bytes(6));
    $before = ['fields' => [['type' => 'text', 'uid' => 'sku']]];
    $after = ['fields' => [['type' => 'text', 'uid' => 'sku'], ['type' => 'number', 'uid' => 'price']]];
    $db->query('INSERT INTO ?n SET ?u', Constants::PROPERTY_TYPES_TABLE, [
        'name' => $name, 'language_code' => ENV_DEF_LANG, 'fields' => json_encode($after['fields'], JSON_THROW_ON_ERROR),
    ]);
    $type = (int) $db->insertId();
    $version = static fn(): int => (int) $db->getOne(
        'SELECT schema_version FROM ?n WHERE type_id = ?i', Constants::PROPERTY_TYPES_TABLE, $type
    );
    $initialVersion = $version();
    $first = $worker->dispatchPropertyTypeRebuild($type, $before, $after, ['force_async' => true])['job_id'];
    $queued = $worker->dispatchPropertyTypeRebuild($type, $after, $after, ['force_sync' => true]);
    expectQueue($queued['status'] === 'queued', 'Synchronous dispatch skipped a pending migration.');
    $second = $queued['job_id'];
    expectQueue($worker->runLifecycleJob($second)['status'] === 'blocked', 'A newer job overtook its predecessor.');

    $failingWorker = new class extends ModelPropertyLifecycle {
        public function rebuildPropertyType(int $typeId, array $beforeTypeData = [], array $afterTypeData = []): array {
            SafeMySQL::gi()->query('UPDATE ?n SET schema_version = schema_version + 7 WHERE type_id = ?i',
                Constants::PROPERTY_TYPES_TABLE, $typeId);
            return ['errors' => ['rebuild_fixture_failed']];
        }
    };
    $failure = $failingWorker->runLifecycleJob($first);
    expectQueue($failure['status'] === 'failed' && $version() === $initialVersion, 'Failed rebuild left a committed write.');
    expectQueue($worker->getLifecycleJob($first)['status'] === 'failed', 'Logical error was stored as success.');
    expectQueue($worker->runLifecycleJob($first)['success'] && $version() === $initialVersion + 1, 'Retry failed.');
    expectQueue($worker->runLifecycleJob($first)['success'] && $version() === $initialVersion + 1, 'Completed job ran twice.');
    expectQueue((int) $db->getOne('SELECT @@session.in_transaction') === 1, 'Worker committed its caller transaction.');

    $db->query("UPDATE ?n SET status = 'running', started_at = NOW() - INTERVAL 2 HOUR WHERE job_id = ?i",
        Constants::PROPERTY_LIFECYCLE_JOBS_TABLE, $second);
    $lock = 'property_lifecycle:property_type:' . $type;
    $peer = new SafeMySQL();
    expectQueue((int) $peer->getOne('SELECT GET_LOCK(?s, 0)', $lock) === 1, 'Cannot initialize peer worker.');
    try {
        $recovered = $worker->recoverStaleRunningJobs(1);
        expectQueue(!in_array($second, $recovered['job_ids'], true), 'Recovery requeued an active worker.');
        $contended = $worker->dispatchPropertyTypeRebuild($type, $after, $after, ['force_sync' => true]);
        expectQueue($contended['status'] === 'queued', 'Dispatch lost a change when the worker was busy.');
    } finally {
        $peer->getOne('SELECT RELEASE_LOCK(?s)', $lock);
    }
    $recovered = $worker->recoverStaleRunningJobs(1);
    expectQueue(in_array($second, $recovered['job_ids'], true), 'Recovery skipped an abandoned job.');
    expectQueue($worker->runLifecycleJob($second)['success'], 'Recovered job failed to finish.');
    $db->query("UPDATE ?n SET status = 'cancelled' WHERE job_id = ?i",
        Constants::PROPERTY_LIFECYCLE_JOBS_TABLE, $contended['job_id']);
    expectQueue($worker->runLifecycleJob($contended['job_id'])['status'] === 'cancelled', 'Cancelled job ran.');

    $properties = SysClass::getModelObject('admin', 'm_properties');
    $typeEdit = ['type_id' => $type, 'name' => $name, 'fields' => $before['fields']];
    expectQueue($properties->updatePropertyTypeData($typeEdit)->isSuccess() && $version() === $initialVersion + 2,
        'Model method skipped the type rebuild.');
    expectQueue($properties->updatePropertyTypeData($typeEdit)->isSuccess() && $version() === $initialVersion + 2,
        'Identical definition bumped the schema version.');
    $typeEdit['fields'] = [];
    expectQueue($properties->updatePropertyTypeData($typeEdit)->isFailure(), 'Empty property type schema accepted.');
    $propertyData = ['name' => $name, 'type_id' => $type, 'entity_type' => 'user', 'default_values' => [
        ['uid' => 'sku', 'type' => 'text', 'default' => 'old']
    ]];
    $property = $properties->updatePropertyData($propertyData)->getId();
    expectQueue($property > 0, 'Could not create property fixture.');
    $propertyData['property_id'] = $property;
    $propertyData['default_values'][0]['default'] = 'new';
    $saved = $properties->updatePropertyData($propertyData);
    expectQueue($saved->getId() === $property && ($saved->getContext()['lifecycle']['success'] ?? false),
        'Saving an existing property bypassed its rebuild.');
    Hook::add('beforePropertyLifecycleDispatch', static function ($scope, $id) use ($property) {
        return $scope === 'property' && $id === $property ? ['success' => false, 'errors' => ['reject_fixture']] : null;
    });
    $propertyData['default_values'][0]['default'] = 'rejected';
    expectQueue($properties->updatePropertyData($propertyData)->isFailure(), 'Model ignored lifecycle failure.');
    $stored = $properties->getPropertyData($property);
    expectQueue(json_decode($stored['default_values'], true)[0]['default'] === 'new', 'Rejected definition was persisted.');
    $rename = ['property_id' => $property, 'type_id' => $type, 'name' => $name . '-updated'];
    expectQueue($properties->updatePropertyData($rename)->isSuccess(), 'Metadata-only update triggered a schema change.');
    expectQueue($properties->updatePropertyData($rename + ['default_values' => '{'])->isFailure(), 'Malformed defaults accepted.');
    expectQueue($properties->getPropertyData($property)['default_values'] === $stored['default_values'], 'Partial update erased stored defaults.');

    $users = SysClass::getModelObject('admin', 'm_user_edit');
    $user = $db->getRow('SELECT user_id, user_role FROM ?n ORDER BY user_id LIMIT 1', Constants::USERS_TABLE);
    $role = (int) $user['user_role'];
    $originalSets = $users->getUserRolePropertySetIds($role);
    $db->query('INSERT INTO ?n SET ?u', Constants::PROPERTY_SETS_TABLE, ['name' => $name, 'language_code' => ENV_DEF_LANG]);
    $set = (int) $db->insertId();
    $db->query('INSERT INTO ?n SET ?u', Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, ['set_id' => $set, 'property_id' => $property]);
    expectQueue($users->updateUserRolePropertySets($role, [...$originalSets, $set])->isSuccess(), 'Could not assign role set.');
    $db->query('INSERT INTO ?n SET ?u', Constants::PROPERTY_VALUES_TABLE, ['entity_id' => $user['user_id'], 'entity_type' => 'user',
        'property_id' => $property, 'set_id' => $set, 'property_values' => '[]', 'language_code' => ENV_DEF_LANG]);
    $value = (int) $db->insertId();
    expectQueue($users->updateUserRolePropertySets($role, $originalSets)->isSuccess(), 'Could not detach role set.');
    expectQueue(!$db->getOne('SELECT 1 FROM ?n WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE, $value),
        'Removing a role assignment left orphaned user values.');

    $db->query('INSERT INTO ?n SET ?u', Constants::PROPERTY_SETS_TABLE, ['name' => $name . '-shared', 'language_code' => ENV_DEF_LANG]);
    $sharedSet = (int) $db->insertId();
    $db->query('INSERT INTO ?n SET ?u', Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, ['set_id' => $sharedSet, 'property_id' => $property]);
    foreach ([Constants::USER => [$set, $sharedSet], Constants::MODERATOR => [$sharedSet]] as $roleId => $extraSets) {
        expectQueue($users->updateUserRolePropertySets($roleId, array_merge($users->getUserRolePropertySetIds($roleId), $extraSets))->isSuccess(),
            'Could not prepare overlapping role assignments.');
    }
    $db->query('INSERT INTO ?n SET ?u', Constants::USERS_TABLE, [
        'email' => $name . '@example.test', 'pwd' => '', 'comment' => '', 'user_role' => Constants::USER,
    ]);
    $userId = (int) $db->insertId();
    $profileValue = ['entity_type' => 'user', 'entity_id' => $userId, 'property_id' => $property,
        'fields' => [['uid' => 'sku', 'type' => 'text', 'value' => 'saved']]];
    $oldValue = $properties->updatePropertiesValueEntities($profileValue + ['set_id' => $set])->getId();
    $sharedValue = $properties->updatePropertiesValueEntities($profileValue + ['set_id' => $sharedSet])->getId();
    expectQueue($oldValue && $sharedValue, 'Could not store role fixture values.');
    $adminId = (int) $db->getOne('SELECT user_id FROM ?n WHERE user_role = ?i LIMIT 1', Constants::USERS_TABLE, Constants::ADMIN);
    expectQueue((new Users([$adminId]))->setUserData($userId, ['user_role' => Constants::MODERATOR]) === 1,
        'Could not change user role.');
    $sharedData = $db->getOne('SELECT property_values FROM ?n WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE, $sharedValue);
    expectQueue(json_decode($sharedData ?: '[]', true)[0]['value'] === 'saved', 'Switching roles lost a shared field.');
    expectQueue(!$db->getOne('SELECT 1 FROM ?n WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE, $oldValue)
        && $properties->updatePropertiesValueEntities($profileValue + ['set_id' => $set])->isFailure(),
        'A stale user form restored a field lost when switching roles.');
} finally {
    $db->query('ROLLBACK');
}
expectQueue(!$db->getOne('SELECT 1 FROM ?n WHERE type_id = ?i', Constants::PROPERTY_TYPES_TABLE, $type),
    'Outer rollback left queue fixture data behind.');
echo "lifecycle-queue OK\n";
