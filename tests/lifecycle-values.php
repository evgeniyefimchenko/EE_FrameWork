<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\Hook;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep each value bound to its original field
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['test-root:']);
$root = realpath($options['test-root'] ?? '');
if (empty($options['test-root']) || !$root || !is_file($root . '/inc/configuration.php')) {
    fwrite(STDERR, "Usage: php lifecycle-values.php --test-root=/path/to/installed/test-copy\n");
    exit(2);
}
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
require_once $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function expectRebuilt(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$lifecycle = SysClass::getModelObject('admin', 'm_property_lifecycle');
Hook::add('propertyLifecycleRuntimeConfig', static function (array $config): array {
    $config['chunk_size'] = 1;
    return $config;
});
$db = SafeMySQL::gi();
$db->query('START TRANSACTION');
try {
    $name = 'lifecycle-values-' . bin2hex(random_bytes(6));
    $named = ['name' => $name, 'language_code' => ENV_DEF_LANG];
    $insert = static function (string $table, array $row) use ($db): int {
        $db->query('INSERT INTO ?n SET ?u', $table, $row);
        return (int) $db->insertId();
    };
    $first = ['uid' => 'sku', 'type' => 'text'];
    $second = ['uid' => 'price', 'type' => 'number'];
    $new = ['uid' => 'label', 'type' => 'text'];
    $oldOrder = [$first, $second];
    $currentOrder = [$second, $new, $first];
    $defaults = [$first + ['default' => 'basic'], $second + ['default' => '15']];
    $categoryType = $insert(Constants::CATEGORIES_TYPES_TABLE, $named);
    $propertyType = $insert(Constants::PROPERTY_TYPES_TABLE, $named + ['fields' => json_encode($currentOrder, JSON_THROW_ON_ERROR)]);
    $property = $insert(Constants::PROPERTIES_TABLE, $named + [
        'entity_type' => 'page', 'type_id' => $propertyType, 'is_multiple' => 0, 'is_required' => 0,
        'search_enabled_default' => 0, 'default_values' => json_encode($defaults, JSON_THROW_ON_ERROR),
    ]);
    $set = $insert(Constants::PROPERTY_SETS_TABLE, $named);
    $address = ['set_id' => $set, 'property_id' => $property];
    $insert(Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, $address);
    $insert(Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE, ['type_id' => $categoryType, 'set_id' => $set]);
    $entityData = ['title' => $name, 'language_code' => ENV_DEF_LANG, 'status' => 'hidden', 'search_enabled' => 0];
    $category = $insert(Constants::CATEGORIES_TABLE, $entityData + ['type_id' => $categoryType]);
    $valueIds = [];
    foreach ([
        'legacy' => [['type' => 'text', 'value' => 'SKU&amp;amp;1'], ['type' => 'number', 'value' => '0']],
        'inherited' => [$first + ['value' => 'basic'], $second + ['value' => '15']],
        'recent' => [$new + ['value' => 'latest edit'], $first + ['value' => 'basic'], $second + ['value' => '15']],
    ] as $case => $stored) {
        $page = $insert(Constants::PAGES_TABLE, ['title' => $name . $case, 'category_id' => $category] + $entityData);
        $valueIds[$case] = $insert(Constants::PROPERTY_VALUES_TABLE, $address + [
            'entity_id' => $page, 'entity_type' => 'page', 'language_code' => ENV_DEF_LANG,
            'property_values' => json_encode($stored, JSON_THROW_ON_ERROR),
        ]);
    }
    $read = static function (int $id) use ($db): array {
        $raw = $db->getOne('SELECT property_values FROM ?n WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE, $id);
        return array_column(json_decode($raw, true, flags: JSON_THROW_ON_ERROR), 'value', 'uid');
    };
    $currentProperty = static fn() => $db->getRow('SELECT * FROM ?n WHERE property_id = ?i', Constants::PROPERTIES_TABLE, $property);
    $oldType = ['fields' => $oldOrder];
    $staleType = ['fields' => [$second]];
    $lifecycle->rebuildPropertyType($propertyType, $oldType, $staleType);
    expectRebuilt($read($valueIds['legacy']) === ['price' => '0', 'label' => '', 'sku' => 'SKU&amp;amp;1'], 'Reordered legacy fields lost their original value or identity.');
    expectRebuilt($read($valueIds['recent'])['label'] === 'latest edit', 'Stale type rebuild removed a newer field.');
    $again = $lifecycle->rebuildPropertyType($propertyType, $oldType, $staleType);
    expectRebuilt($again['property_values_updated'] === 0, 'Repeated type rebuild rewrote stable values.');

    $before = $currentProperty();
    $changed = json_decode($before['default_values'], true, flags: JSON_THROW_ON_ERROR);
    $changed[0]['default'] = '40';
    $db->query('UPDATE ?n SET default_values = ?s WHERE property_id = ?i', Constants::PROPERTIES_TABLE, json_encode($changed, JSON_THROW_ON_ERROR), $property);
    $lifecycle->rebuildProperty($property, $before, $before);
    expectRebuilt($read($valueIds['inherited'])['price'] === '40', 'Old default did not follow the current saved definition.');
    expectRebuilt($read($valueIds['legacy'])['price'] === '0' && $read($valueIds['recent'])['label'] === 'latest edit', 'New default overwrote customized values.');
    $again = $lifecycle->rebuildProperty($property, $before, $before);
    expectRebuilt($again['property_values_updated'] === 0, 'Repeated default rebuild rewrote stable values.');

    // Historical rows can outlive the last assignment of a set to a category type.
    $formerSet = $insert(Constants::PROPERTY_SETS_TABLE, ['name' => $name . '-former'] + $named);
    $insert(Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, ['set_id' => $formerSet, 'property_id' => $property]);
    foreach (['category' => $category, 'page' => $page] as $entityType => $entityId) {
        $insert(Constants::PROPERTY_VALUES_TABLE, [
            'set_id' => $formerSet, 'property_id' => $property, 'entity_type' => $entityType,
            'entity_id' => $entityId, 'language_code' => ENV_DEF_LANG, 'property_values' => '[]',
        ]);
    }
    $properties = SysClass::getModelObject('admin', 'm_properties');
    $properties->deletePreviousProperties($formerSet);
    expectRebuilt(!(int) $db->getOne('SELECT COUNT(*) FROM ?n WHERE set_id = ?i', Constants::PROPERTY_VALUES_TABLE, $formerSet),
        'Clearing the last member abandoned historical values on former owners.');
    expectRebuilt($read($valueIds['recent'])['label'] === 'latest edit', 'Clearing the former set changed the other set on the same owner.');
    expectRebuilt((bool) $db->getOne('SELECT @@session.in_transaction'), 'Rebuild committed the caller transaction.');
} finally {
    $db->query('ROLLBACK');
}
echo "lifecycle-values OK\n";
