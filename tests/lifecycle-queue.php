<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;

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
} finally {
    $db->query('ROLLBACK');
}
expectQueue(!$db->getOne('SELECT 1 FROM ?n WHERE type_id = ?i', Constants::PROPERTY_TYPES_TABLE, $type),
    'Outer rollback left queue fixture data behind.');
echo "lifecycle-queue OK\n";
