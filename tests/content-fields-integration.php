<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\ContentApiService;
use classes\system\OperationResult;
use classes\system\SysClass;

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
        $context = $entityType === 'page' ? ['category_id' => $category] : ['type_id' => $type];
        $selected = successData($api->listEntities($entityType, $context + $address + [
            'language_code' => $lang, 'field_uid' => 'price',
        ]));
        expectContent(array_column($selected['items'], 'field_value') === ['0'], "$entityType localized field selection lost zero.");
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

    $worker = SysClass::getModelObject('admin', 'm_property_lifecycle');
    $properties = SysClass::getModelObject('admin', 'm_properties');
    $otherLanguage = $lang === 'RU' ? 'EN' : 'RU';
    $translated = $insert(Constants::CATEGORIES_TABLE, array_replace($entityData, ['language_code' => $otherLanguage, 'type_id' => $type]));
    $translatedPage = $insert(Constants::PAGES_TABLE, array_replace($entityData, ['language_code' => $otherLanguage, 'category_id' => $translated]));
    $stats = $worker->syncPropertySetChange($set, [], [$property]);
    expectContent($stats['inserted_values'] === 2 && $stats['deleted_values'] === 0, 'Replaying a stale set removal changed current membership.');
    $fieldsFor = static function (int $id, string $owner, string $language) use ($properties, $set, $property): array {
        $row = $properties->getPropertyValuesForEntity($id, $owner, $property, $set, $language);
        return array_column($row['fields'] ?? [], 'value', 'uid');
    };
    expectContent($fieldsFor($page, 'page', $lang)['price'] === '0', 'Set rebuild overwrote an edited price.');
    expectContent($fieldsFor($translatedPage, 'page', $otherLanguage)['sku'] === 'default', 'Missing page defaults in owner language.');
    expectContent($fieldsFor($translatedPage, 'page', $lang) === [], 'Page defaults leaked into another language.');
    $addressedPage = $address + ['entity_type' => 'page', 'entity_id' => $page];
    expectContent($properties->updatePropertiesValueEntities($addressedPage, $lang, true)->getCode() === 'noop'
        && $fieldsFor($page, 'page', $lang)['price'] === '0', 'Initialization overwrote an existing value.');
    $repeat = $worker->syncCategoryTypeChange($type, [], []);
    expectContent($repeat['inserted_values'] === 0 && $repeat['deleted_values'] === 0, 'Repeat reconciliation changed existing rows.');

    $before = $properties->getPropertyData($property, $lang);
    expectContent(ee_property_hook_definition($property, $lang)['entity_type'] === 'all', 'Wrong initial search definition.');
    $legacy = $insert(Constants::PROPERTY_VALUES_TABLE, $address + ['entity_type' => 'category', 'entity_id' => $translated,
        'language_code' => $lang, 'property_values' => '[]']);
    $db->query("UPDATE ?n SET entity_type = 'page' WHERE property_id = ?i", Constants::PROPERTIES_TABLE, $property);
    expectContent(ee_property_hook_definition($property, $lang)['entity_type'] === 'page', 'Search hook kept an obsolete definition.');
    $result = $worker->rebuildProperty($property, $before, array_replace($before, ['entity_type' => 'page']));
    expectContent($result['property_values_deleted'] === 3 && $fieldsFor($translated, 'category', $otherLanguage) === []
        && !$db->getOne('SELECT 1 FROM ?n WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE, $legacy),
        'Narrowing applicability missed a category in another language.');
    expectContent($fieldsFor($translatedPage, 'page', $otherLanguage)['sku'] === 'default' && $fieldsFor($page, 'page', $lang)['price'] === '0',
        'Narrowing applicability lost a valid page value.');

    $roleOnlySet = $insert(Constants::PROPERTY_SETS_TABLE, array_replace($named, ['name' => $name . '-profile']));
    $db->query("UPDATE ?n SET entity_type = 'all' WHERE property_id = ?i", Constants::PROPERTIES_TABLE, $property);
    $insert(Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, ['set_id' => $roleOnlySet, 'property_id' => $property]);
    $userId = (int) $db->getOne('SELECT user_id FROM ?n ORDER BY user_id LIMIT 1', Constants::USERS_TABLE);
    $userRole = (int) $db->getOne('SELECT user_role FROM ?n WHERE user_id = ?i', Constants::USERS_TABLE, $userId);
    $insert(Constants::USER_ROLE_TO_PROPERTY_SET_TABLE, ['role_id' => $userRole, 'set_id' => $roleOnlySet]);
    $unlinked = $insert(Constants::PROPERTY_VALUES_TABLE, ['entity_type' => 'user', 'entity_id' => $userId, 'language_code' => $lang,
        'set_id' => $roleOnlySet, 'property_id' => $property, 'property_values' => '[]']);
    $failedChange = $properties->replacePropertySetMembers($roleOnlySet, [2147483647]);
    expectContent($failedChange->isFailure() && $db->getOne('SELECT 1 FROM ?n WHERE set_id = ?i AND property_id = ?i',
        Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, $roleOnlySet, $property), 'Failed replacement partially unlinked the old set.');
    $removed = $properties->deletePropertiesFromSet($roleOnlySet, [$property]);
    expectContent($removed->isSuccess() && $removed->getData()['lifecycle']['deleted_values'] === 1,
        'Removing a field through the model missed the role-only set.');
    $pruned = $worker->syncPropertySetChange($roleOnlySet, [], [$property]);
    expectContent($properties->propertySetDelete($roleOnlySet)->getCode() === 'property_set_delete_blocked',
        'Empty set still assigned to a role was deleted.');
    expectContent($pruned['deleted_values'] === 0 && !$db->getOne('SELECT 1 FROM ?n WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE, $unlinked),
        'Removing a field from a role-only set left a stored profile value.');
    expectContent((int) ee_page_hook_context($page)['category_id'] === $category, 'Wrong initial filter category.');
    $db->query('UPDATE ?n SET category_id = ?i WHERE page_id = ?i', Constants::PAGES_TABLE, $translated, $page);
    expectContent((int) ee_page_hook_context($page)['category_id'] === $translated, 'Filter hook indexed the old category.');
    expectContent((bool) $db->getOne('SELECT @@session.in_transaction'), 'Content API committed the outer test transaction.');
} finally {
    $db->query('ROLLBACK');
}
echo "content-fields-integration OK\n";
