<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\ContentApiService;
use classes\system\OperationResult;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent test the content API against an isolated installation
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', ['test-root:']);
$root = isset($options['test-root']) && is_string($options['test-root']) ? realpath($options['test-root']) : false;
if (!$root || !is_file($root . '/inc/configuration.php')) {
    fwrite(STDERR, "Usage: php content-fields-integration.php --test-root=/path/to/installed/test-copy\n");
    exit(2);
}
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
require_once $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function expectContent(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function successData(OperationResult $result): array {
    expectContent($result->isSuccess(), $result->getCode() . ': ' . $result->getMessage());
    return $result->getData();
}

$api = new ContentApiService();
$db = SafeMySQL::gi();
$db->query('START TRANSACTION');
try {
    $name = 'content-fields-' . bin2hex(random_bytes(6));
    $lang = ENV_DEF_LANG;
    $named = ['name' => $name, 'language_code' => $lang];
    $definitions = [
        ['uid' => 'sku', 'type' => 'text', 'default' => 'default'],
        ['uid' => 'price', 'type' => 'number', 'required' => 1],
    ];
    $insert = static function (string $table, array $row) use ($db): int {
        $db->query('INSERT INTO ?n SET ?u', $table, $row);
        return (int) $db->insertId();
    };
    $type = $insert(Constants::CATEGORIES_TYPES_TABLE, $named);
    $propertyType = $insert(Constants::PROPERTY_TYPES_TABLE, $named + ['fields' => json_encode($definitions, JSON_THROW_ON_ERROR)]);
    $property = $insert(Constants::PROPERTIES_TABLE, $named + [
        'type_id' => $propertyType, 'entity_type' => 'all', 'is_multiple' => 0, 'is_required' => 0,
        'search_enabled_default' => 0, 'default_values' => json_encode($definitions, JSON_THROW_ON_ERROR),
    ]);
    $set = $insert(Constants::PROPERTY_SETS_TABLE, $named);
    $address = ['set_id' => $set, 'property_id' => $property];
    $insert(Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, $address);
    $insert(Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE, ['type_id' => $type, 'set_id' => $set]);
    $entityData = ['title' => $name, 'language_code' => $lang, 'status' => 'hidden', 'search_enabled' => 0];
    $category = $insert(Constants::CATEGORIES_TABLE, $entityData + ['type_id' => $type]);
    $page = $insert(Constants::PAGES_TABLE, $entityData + ['category_id' => $category]);

    foreach (['category' => $category, 'page' => $page] as $entityType => $id) {
        $valueId = $insert(Constants::PROPERTY_VALUES_TABLE, $address + [
            'entity_type' => $entityType, 'entity_id' => $id, 'language_code' => $lang,
            'property_values' => '[{"type":"text","value":"keep"},{"type":"number","value":"100"}]',
        ]);
        $patch = ['language_code' => $lang, 'properties' => [$address + ['fields' => [['uid' => 'price', 'value' => 0]]]]];
        successData($api->updateEntity($entityType, $id, $patch));
        successData($api->updateEntity($entityType, $id, $patch));
        $read = successData($api->getEntity($entityType, $id, $lang));
        expectContent(array_column($read['properties'][0]['fields'], 'value', 'uid') === ['sku' => 'keep', 'price' => '0'], "$entityType PATCH lost a sibling or zero.");
        $raw = $db->getOne('SELECT property_values FROM ?n WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE, $valueId);
        $fields = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        expectContent(array_column($fields, 'value', 'uid') === ['sku' => 'keep', 'price' => '0'], "$entityType returned different values from storage.");

        $patch['title'] = $name . '-invalid';
        $patch['properties'][0]['fields'] = [['uid' => 'price', 'value' => 99], ['uid' => 'unknown', 'value' => 1]];
        $failed = $api->updateEntity($entityType, $id, $patch);
        expectContent($failed->getCode() === 'validation_error' && ($failed->getContext()['uid'] ?? '') === 'unknown', "$entityType failed to identify invalid UID.");
        $after = successData($api->getEntity($entityType, $id, $lang));
        expectContent($after['entity']['title'] === $name && $after['properties'] === $read['properties'], "$entityType invalid payload partially applied.");
    }
    $missing = $api->createEntity('page', ['category_id' => $category, 'title' => $name . '-incomplete', 'language_code' => $lang]);
    expectContent($missing->getCode() === 'validation_error' && ($missing->getContext()['uid'] ?? '') === 'price', 'Required field omitted on creation.');
    expectContent((bool) $db->getOne('SELECT @@session.in_transaction'), 'Content API committed the outer test transaction.');
} finally {
    $db->query('ROLLBACK');
}
echo "content-fields-integration OK\n";
