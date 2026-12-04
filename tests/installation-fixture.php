<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\ContentApiService;
use classes\system\ContentBindingService;
use classes\system\FileSystem;
use classes\system\StorageCategoryService;
use classes\system\AuthIdentityService;
use classes\system\AuthService;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent verify IDs, values and uploaded bytes after restoring the same release
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function fixtureCheck(bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

function fixtureSeed(string $root, string $statePath): void {
    AuthService::ensureInfrastructure();
    $stream = fopen($statePath, 'xb');
    fixtureCheck(is_resource($stream), 'Use a new private state file for seed.');
    $db = SafeMySQL::gi();
    $prefix = 'ee-fixture-' . bin2hex(random_bytes(6));
    $fileName = $prefix . '.txt';
    $relative = 'uploads/' . $fileName;
    $lang = ENV_DEF_LANG;
    $state = ['prefix' => $prefix, 'language' => $lang, 'file_relative' => $relative];
    $fileCreated = false;
    $committed = false;
    try {
        $db->query('START TRANSACTION');
        $insert = static function (string $table, array $row) use ($db): int {
            $db->query('INSERT INTO ?n SET ?u', $table, $row);
            return (int) $db->insertId();
        };
        $staffId = $insert(Constants::USERS_TABLE, [
            'name' => $prefix, 'email' => $prefix . '@example.test', 'active' => 2, 'user_role' => Constants::USER,
            'pwd' => '', 'comment' => '',
        ]);
        $state['identity_id'] = AuthIdentityService::upsertIdentity($staffId, 'yandex', [
            'provider_user_id' => $prefix, 'provider_email' => $prefix . '@example.test', 'name' => $prefix,
        ]);
        $state['identity_user_id'] = $staffId;
        $named = ['name' => $prefix, 'language_code' => $lang];
        $state['category_type_id'] = $insert(Constants::CATEGORIES_TYPES_TABLE, $named);
        $state['set_id'] = $insert(Constants::PROPERTY_SETS_TABLE, $named);
        $insert(Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE, ['type_id' => $state['category_type_id'], 'set_id' => $state['set_id']]);
        $category = ['type_id' => $state['category_type_id'], 'language_code' => $lang];
        $state['storage_id'] = $insert(Constants::CATEGORIES_TABLE, $category + ['title' => $prefix . '-storage', 'status' => 'hidden', 'search_enabled' => 0]);
        $state['catalog_id'] = $insert(Constants::CATEGORIES_TABLE, $category + ['title' => $prefix . '-catalog']);
        $insert(Constants::GLOBAL_OPTIONS, ['option_key' => 'ee.storage.root.' . $state['storage_id'], 'option_value' => (string) $state['storage_id']]);
        $fieldLists = [
            'contact' => [['uid' => 'phone', 'type' => 'phone'], ['uid' => 'region', 'type' => 'text']],
            'card' => [['uid' => 'sku', 'type' => 'text'], ['uid' => 'attachment', 'type' => 'file']],
        ];
        foreach ($fieldLists as $key => $fields) {
            $label = ['name' => $prefix . '-' . $key, 'language_code' => $lang];
            $json = json_encode($fields, JSON_THROW_ON_ERROR);
            $typeId = $insert(Constants::PROPERTY_TYPES_TABLE, $label + ['fields' => $json]);
            $propertyId = $insert(Constants::PROPERTIES_TABLE, $label + [
                'type_id' => $typeId, 'entity_type' => $key === 'card' ? 'page' : 'category',
                'default_values' => $json, 'is_multiple' => 0, 'is_required' => 0,
            ]);
            $insert(Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, ['set_id' => $state['set_id'], 'property_id' => $propertyId]);
            $state['properties'][$key] = ['type_id' => $typeId, 'property_id' => $propertyId];
        }
        $value = static function (string $owner, int $id, string $key, array $fields) use ($insert, $state, $lang): int {
            return $insert(Constants::PROPERTY_VALUES_TABLE, [
                'entity_type' => $owner, 'entity_id' => $id, 'language_code' => $lang,
                'set_id' => $state['set_id'], 'property_id' => $state['properties'][$key]['property_id'],
                'property_values' => json_encode($fields, JSON_THROW_ON_ERROR),
            ]);
        };
        $state['phone'] = '+7 000 000 ' . random_int(1000, 9999);
        $state['phone_value_id'] = $value('category', $state['storage_id'], 'contact', [
            ['uid' => 'region', 'type' => 'text', 'value' => 'test'],
            ['uid' => 'phone', 'type' => 'phone', 'value' => $state['phone']],
        ]);
        $state['binding'] = $prefix . '.phone';
        $reference = ['category_id' => $state['storage_id'], 'set_id' => $state['set_id'], 'property_id' => $state['properties']['contact']['property_id'], 'field_uid' => 'phone'];
        $state['binding_option_id'] = $insert(Constants::GLOBAL_OPTIONS, [
            'option_key' => 'content.binding.' . $lang . '.' . $state['binding'],
            'option_value' => json_encode($reference, JSON_THROW_ON_ERROR),
        ]);
        $bytes = "EE_FrameWork release fixture\n" . $prefix . "\n";
        $file = fopen($root . '/' . $relative, 'xb');
        fixtureCheck(is_resource($file), 'Could not create fixture upload.');
        $fileCreated = true;
        try {
            fixtureCheck(fwrite($file, $bytes) === strlen($bytes), 'Short write to fixture upload.');
        } finally {
            fclose($file);
        }
        $state['sha256'] = hash('sha256', $bytes);
        $state['file_id'] = $insert(Constants::FILES_TABLE, [
            'name' => $fileName, 'original_name' => $fileName, 'file_path' => $root . '/' . $relative,
            'file_url' => '/' . $relative, 'mime_type' => 'text/plain', 'size' => strlen($bytes), 'file_hash' => md5($bytes),
        ]);
        foreach (['A', 'B'] as $suffix) {
            $sku = $prefix . '-' . $suffix;
            $id = $insert(Constants::PAGES_TABLE, ['category_id' => $state['catalog_id'], 'title' => $sku, 'language_code' => $lang]);
            $fileRef = $suffix === 'A' ? (string) $state['file_id'] : '';
            $valueId = $value('page', $id, 'card', [
                ['uid' => 'sku', 'type' => 'text', 'value' => $sku],
                ['uid' => 'attachment', 'type' => 'file', 'value' => $fileRef],
            ]);
            $state['cards'][] = ['page_id' => $id, 'sku' => $sku, 'attachment' => $fileRef, 'value_id' => $valueId];
        }
        $encoded = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        fixtureCheck(fwrite($stream, $encoded) === strlen($encoded) && fflush($stream), 'Short write to fixture state.');
        $db->query('COMMIT');
        $committed = true;
    } finally {
        fclose($stream);
        if (!$committed) {
            $db->query('ROLLBACK');
            if ($fileCreated) {
                unlink($root . '/' . $relative);
            }
            unlink($statePath);
        }
    }
}

function fixtureVerify(string $root, array $state): void {
    $db = SafeMySQL::gi();
    $lang = $state['language'];
    $prefix = $state['prefix'];
    fixtureCheck(preg_match('/^ee-fixture-[0-9a-f]{12}$/D', $prefix) === 1, 'Invalid fixture prefix.');
    $valueId = static fn(string $owner, int $id, int $property) => (int) $db->getOne(
        'SELECT value_id FROM ?n WHERE entity_type = ?s AND entity_id = ?i AND set_id = ?i AND property_id = ?i AND language_code = ?s',
        Constants::PROPERTY_VALUES_TABLE, $owner, $id, $state['set_id'], $property, $lang
    );
    $bindingId = (int) $db->getOne('SELECT option_id FROM ?n WHERE option_key = ?s', Constants::GLOBAL_OPTIONS, 'content.binding.' . $lang . '.' . $state['binding']);
    fixtureCheck($bindingId === $state['binding_option_id'], 'Binding ID changed.');
    fixtureCheck(StorageCategoryService::contains($state['storage_id']), 'Storage category lost its marker.');
    fixtureCheck(ContentBindingService::read($state['binding'], $lang) === $state['phone'], 'Bound phone changed.');
    fixtureCheck($valueId('category', $state['storage_id'], $state['properties']['contact']['property_id']) === $state['phone_value_id'], 'Phone value ID changed.');
    foreach ($state['properties'] as $key => $property) {
        $type = (int) $db->getOne('SELECT type_id FROM ?n WHERE property_id = ?i AND name = ?s', Constants::PROPERTIES_TABLE, $property['property_id'], $prefix . '-' . $key);
        fixtureCheck($type === $property['type_id'], 'Property definition or type ID changed: ' . $key);
    }
    $api = new ContentApiService();
    foreach ($state['cards'] as $card) {
        $result = $api->getEntity('page', $card['page_id'], $lang);
        fixtureCheck($result->isSuccess(), 'Card read failed: ' . $result->getMessage());
        $data = $result->getData();
        fixtureCheck((int) $data['entity']['category_id'] === $state['catalog_id'], 'Card category changed.');
        $properties = array_column($data['properties'], null, 'property_id');
        $propertyId = $state['properties']['card']['property_id'];
        $row = $properties[$propertyId] ?? [];
        fixtureCheck(($row['set_id'] ?? null) === $state['set_id'], 'Card set changed.');
        $fields = array_column($row['fields'], 'value', 'uid');
        fixtureCheck(($fields['sku'] ?? null) === $card['sku'] && ($fields['attachment'] ?? null) === $card['attachment'], 'SKU or linked file ID changed.');
        fixtureCheck($valueId('page', $card['page_id'], $propertyId) === $card['value_id'], 'Card value ID changed.');
    }
    foreach ([$state['catalog_id'], $state['storage_id']] as $id) {
        fixtureCheck((int) $db->getOne('SELECT type_id FROM ?n WHERE category_id = ?i', Constants::CATEGORIES_TABLE, $id) === $state['category_type_id'], 'Category type ID changed.');
    }
    $relative = 'uploads/' . $prefix . '.txt';
    $path = realpath($root . '/' . $relative);
    fixtureCheck($path !== false && $relative === $state['file_relative'], 'Fixture upload is missing from this installation.');
    $row = FileSystem::getFileData($state['file_id'], false);
    fixtureCheck(is_array($row) && realpath($row['file_path']) === $path && $row['file_url'] === '/' . $relative, 'File record does not resolve to this installation.');
    fixtureCheck(hash_file('sha256', $path) === $state['sha256'] && md5_file($path) === $row['file_hash'] && filesize($path) === (int) $row['size'], 'File bytes or metadata changed.');
}

[$script, $mode, $rootArg, $stateArg] = array_pad($argv, 4, null);
$root = $rootArg ? realpath($rootArg) : false;
$stateDir = $stateArg ? realpath(dirname($stateArg)) : false;
if (!in_array($mode, ['seed', 'check'], true) || !$root || !$stateDir || !is_file($root . '/inc/configuration.php')) {
    fwrite(STDERR, "Usage: php installation-fixture.php seed|check /absolute/staging/root /private/state.json\n");
    exit(2);
}
$statePath = $stateDir . DIRECTORY_SEPARATOR . basename($stateArg);
fixtureCheck(!str_starts_with($statePath, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR), 'Keep fixture state outside the installation.');
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
require_once $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();
fixtureCheck(realpath(ENV_SITE_PATH) === $root, 'Configuration points to another installation.');
if ($mode === 'seed') {
    fixtureSeed($root, $statePath);
} else {
    $state = json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR);
    fixtureVerify($root, $state);
    $identity = AuthIdentityService::findIdentity('yandex', $state['prefix']);
    fixtureCheck((int) ($identity['identity_id'] ?? 0) === $state['identity_id']
        && (int) ($identity['user_id'] ?? 0) === $state['identity_user_id'], 'Provider identity changed after restore.');
}
echo "installation-fixture $mode OK\n";
