<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\Hook;
use classes\system\OperationResult;
use classes\system\ProductLifecycleStructureService;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep inherited and direct assignments consistent
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['test-root:']);
$root = isset($options['test-root']) && is_string($options['test-root']) ? realpath($options['test-root']) : false;
if (!$root || !is_file($root . '/inc/configuration.php')) {
    fwrite(STDERR, "Usage: php lifecycle-types.php --test-root=/path/to/installed/test-copy\n");
    exit(2);
}
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
require $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function expectType(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function savedType(OperationResult $result): int {
    expectType($result->isSuccess(), $result->getCode() . ': ' . $result->getMessage());
    return (int) $result->getId();
}

$db = SafeMySQL::gi();
$types = SysClass::getModelObject('admin', 'm_categories_types');
$pages = SysClass::getModelObject('admin', 'm_pages');
$categories = SysClass::getModelObject('admin', 'm_categories');
$properties = SysClass::getModelObject('admin', 'm_properties');
$lifecycle = SysClass::getModelObject('admin', 'm_property_lifecycle');
$lang = ENV_DEF_LANG === 'EN' ? 'RU' : 'EN';
$prefix = 'lifecycle-type-' . bin2hex(random_bytes(5));
$insert = static function (string $table, array $row) use ($db): int {
    $db->query('INSERT INTO ?n SET ?u', $table, $row);
    return (int) $db->insertId();
};
$rows = static function (string $entity, int $id) use ($db, $lang): array {
    $data = $db->getInd('set_id', 'SELECT set_id, value_id, property_values FROM ?n WHERE entity_type = ?s AND entity_id = ?i AND language_code = ?s',
        Constants::PROPERTY_VALUES_TABLE, $entity, $id, $lang);
    ksort($data);
    return $data;
};
$db->query('START TRANSACTION');
try {
    $named = ['name' => $prefix, 'language_code' => $lang];
    $fields = '[{"uid":"sku","type":"text","default":"initial"}]';
    $fieldType = $insert(Constants::PROPERTY_TYPES_TABLE, $named + ['fields' => $fields]);
    $property = $insert(Constants::PROPERTIES_TABLE, $named + [
        'type_id' => $fieldType, 'entity_type' => 'all', 'is_multiple' => 0, 'is_required' => 0,
        'search_enabled_default' => 0, 'default_values' => $fields,
    ]);
    $sets = [];
    foreach (['old', 'new', 'shared'] as $name) {
        $sets[$name] = $insert(Constants::PROPERTY_SETS_TABLE, ['name' => $prefix . $name, 'language_code' => $lang]);
        $insert(Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, ['set_id' => $sets[$name], 'property_id' => $property]);
    }
    ['old' => $old, 'new' => $new, 'shared' => $shared] = $sets;
    $left = savedType($types->updateCategoriesTypeData(['name' => $prefix . 'A'], $lang, [$old]));
    $right = savedType($types->updateCategoriesTypeData(['name' => $prefix . 'B'], $lang, [$new]));
    $childData = ['name' => $prefix . 'child', 'parent_type_id' => $left];
    $child = savedType($types->updateCategoriesTypeData($childData, $lang, [$shared]));
    $grand = savedType($types->updateCategoriesTypeData(['name' => $prefix . 'grand', 'parent_type_id' => $child], $lang));
    $category = $insert(Constants::CATEGORIES_TABLE, ['type_id' => $grand, 'title' => $prefix, 'language_code' => $lang]);
    $other = $insert(Constants::CATEGORIES_TABLE, ['type_id' => $left, 'title' => $prefix . 'other', 'language_code' => $lang]);
    $entityData = ['title' => $prefix, 'language_code' => $lang, 'status' => 'hidden', 'search_enabled' => 0];
    $page = $insert(Constants::PAGES_TABLE, $entityData + ['category_id' => $category]);
    $subpage = $insert(Constants::PAGES_TABLE, $entityData + ['category_id' => $category, 'parent_page_id' => $page]);
    $pageCategory = static fn(int $id): int => (int) $db->getOne('SELECT category_id FROM ?n WHERE page_id = ?i', Constants::PAGES_TABLE, $id);

    $properties->createPropertiesValueEntities('category', $category, ['language_code' => $lang]);
    expectType(isset($rows('category', $category)[$old]), 'Category defaults missing when called with its own ID.');
    $before = $types->getCategoriesTypeSetsData($grand);
    expectType(in_array($old, $before, true) && in_array($shared, $before, true), 'Grandchild inheritance missing.');
    $change = $childData;
    $change['type_id'] = $child;
    $change['parent_type_id'] = $right;
    $sharedValue = $rows('category', $category)[$shared];
    $db->query('UPDATE ?n SET property_values = ?s WHERE value_id = ?i', Constants::PROPERTY_VALUES_TABLE,
        '[{"uid":"sku","type":"text","value":"KEEP"}]', $sharedValue['value_id']);
    $sharedValue = $rows('category', $category)[$shared];

    $writer = new ModelCategoriesTypes();
    savedType($writer->updateCategoriesTypeData($change, $lang, [$shared]));
    foreach ([['category', $category], ['page', $page], ['page', $subpage]] as [$kind, $id]) {
        $values = $rows($kind, $id);
        expectType(isset($values[$new], $values[$shared]) && !isset($values[$old]), "Wrong sets for $kind $id after reparent.");
    }
    foreach (['page' => $page, 'category' => $category] as $entityType => $id) {
        $address = ['entity_type' => $entityType, 'entity_id' => $id, 'property_id' => $property, 'fields' => [['uid' => 'sku', 'value' => 'valid']]];
        expectType($properties->updatePropertiesValueEntities($address + ['set_id' => $old], $lang)->isFailure(), 'A detached set accepted a stale write.');
        expectType($properties->updatePropertiesValueEntities($address + ['set_id' => $new], ENV_DEF_LANG)->isFailure(), 'A write used another owner language.');
        expectType($properties->updatePropertiesValueEntities($address + ['set_id' => $new], $lang)->isSuccess(), 'A valid inherited assignment was rejected.');
    }
    $notInSet = $insert(Constants::PROPERTIES_TABLE, ['name' => $prefix . 'other-field', 'type_id' => $fieldType,
        'language_code' => $lang, 'entity_type' => 'all', 'default_values' => $fields]);
    $invalidField = ['entity_type' => 'page', 'entity_id' => $page, 'set_id' => $new, 'property_id' => $notInSet, 'fields' => [['uid' => 'sku', 'value' => 'stale']]];
    expectType($properties->updatePropertiesValueEntities($invalidField, $lang)->isFailure(), 'A property outside the assigned set was saved.');
    expectType($rows('category', $category)[$shared] === $sharedValue, 'Reparenting overwrote a shared value.');
    expectType(!in_array($grand, $types->getAllTypeChildrensIds($left)) && in_array($grand, $types->getAllTypeChildrensIds($right)), 'Stale tree in another model instance.');
    expectType($types->getAllTypeParentsIds(2147483647) === [], 'Missing type must have no parents.');
    expectType($types->updateCategoriesTypeData(['type_id' => $right, 'name' => $prefix . 'B', 'parent_type_id' => $grand], $lang)->isFailure(), 'A type cycle was accepted.');
    savedType($writer->updateCategoriesTypeData(['type_id' => $child, 'name' => $prefix . 'renamed'], $lang));
    expectType((int) $types->getCategoriesTypeData($child, $lang)['parent_type_id'] === $right, 'Renaming removed the parent.');

    $stale = $lifecycle->syncCategoryTypeChange($right, [$old], [$left]);
    expectType(in_array($grand, $stale['all_type_ids'], true) && !in_array($old, $stale['set_ids'], true), 'Delayed job used obsolete scope.');
    expectType($rows('category', $category)[$shared] === $sharedValue, 'Repeated reconciliation replaced stored data.');

    savedType($pages->updatePageData($entityData + ['page_id' => $subpage, 'category_id' => $category, 'parent_page_id' => $page], $lang));
    savedType($pages->updatePageData($entityData + ['page_id' => $page, 'category_id' => $other], $lang));
    foreach ([$page, $subpage] as $id) {
        expectType($pageCategory($id) === $other && array_keys($rows('page', $id)) === [$old], 'Page move left old category or property rows.');
    }
    expectType((int) $db->getOne('SELECT COUNT(DISTINCT slug) FROM ?n WHERE page_id IN (?a)', Constants::PAGES_TABLE, [$page, $subpage]) === 2, 'Moved pages have conflicting slugs.');
    expectType($rows('category', $category)[$shared] === $sharedValue, 'Moving a page changed its former category value.');
    savedType($categories->updateCategoryData($entityData + ['category_id' => $other, 'type_id' => $right], $lang));
    expectType(array_keys($rows('category', $other)) === [$new] && array_keys($rows('page', $subpage)) === [$new], 'Category type change skipped non-default language owners.');

    $unknownSet = 2147483647;
    expectType(!$db->getOne('SELECT set_id FROM ?n WHERE set_id = ?i', Constants::PROPERTY_SETS_TABLE, $unknownSet), 'Fixture set unexpectedly exists.');
    expectType($types->updateCategoriesTypeSetsData($right, [$unknownSet])->isFailure(), 'Foreign key failure reported as success.');
    expectType($types->getDirectCategoriesTypeSetsData($right) === [$new], 'SQL failure committed removal of the previous set.');

    // A WordPress import can map pages of several types. Only object cards receive lifecycle metadata.
    $wpLang = 'ZX';
    $insert(Constants::PROPERTY_TYPES_TABLE, ['name' => 'Одно поле выбора', 'language_code' => $wpLang, 'fields' => '[{"uid":"editorial_choice","type":"select"}]']);
    $wpType = savedType($types->updateCategoriesTypeData(['name' => 'Resorts'], $wpLang));
    $wpChild = savedType($types->updateCategoriesTypeData(['name' => 'Places', 'parent_type_id' => $wpType], $wpLang));
    $unrelated = savedType($types->updateCategoriesTypeData(['name' => 'Articles'], $wpLang));
    $wpEntity = ['title' => $prefix, 'language_code' => $wpLang, 'status' => 'hidden', 'search_enabled' => 0];
    $resort = $insert(Constants::CATEGORIES_TABLE, $wpEntity + ['type_id' => $wpChild]);
    $news = $insert(Constants::CATEGORIES_TABLE, $wpEntity + ['type_id' => $unrelated]);
    $card = $insert(Constants::PAGES_TABLE, $wpEntity + ['category_id' => $resort]);
    $local = $insert(Constants::PAGES_TABLE, $wpEntity + ['category_id' => $resort]);
    $article = $insert(Constants::PAGES_TABLE, $wpEntity + ['category_id' => $news]);
    $job = 9876543;
    foreach ([$article, $card] as $id) {
        $insert(Constants::IMPORT_MAP_TABLE, ['job_id' => $job, 'source_key' => $prefix, 'map_type' => 'page', 'source_id' => (string) $id, 'local_id' => $id]);
    }
    $installed = ProductLifecycleStructureService::ensureObjectLifecycleSet($wpLang);
    $wpSet = $installed['set_id'];
    $status = $installed['property_ids']['card_status'];
    $source = $installed['property_ids']['source'];
    $field = static function (int $id, int $propertyId) use ($db, $wpSet, $wpLang): array {
        $raw = $db->getOne("SELECT property_values FROM ?n WHERE entity_type = 'page' AND entity_id = ?i AND set_id = ?i AND property_id = ?i AND language_code = ?s",
            Constants::PROPERTY_VALUES_TABLE, $id, $wpSet, $propertyId, $wpLang);
        return $raw ? json_decode($raw, true, flags: JSON_THROW_ON_ERROR)[0] : [];
    };
    expectType($installed['seed']['pages_total'] === 2 && $field($article, $status) === [], 'Global seed selected an unrelated page.');
    expectType($field($card, $status)['uid'] === 'editorial_choice' && $field($card, $status)['value'] === ['hidden'], 'Generic assignment defaults masked the initial card status.');
    $editor = $field($card, $status);
    $editor['value'] = ['pending_review'];
    savedType($properties->updatePropertiesValueEntities(['entity_type' => 'page', 'entity_id' => $card, 'set_id' => $wpSet, 'property_id' => $status, 'fields' => [$editor]], $wpLang));
    $localSource = $field($local, $source);
    $scoped = ProductLifecycleStructureService::ensureObjectLifecycleSet($wpLang, $job);
    expectType($scoped['seed']['pages_total'] === 1 && $field($article, $source) === [], 'Job mapping overrode the object type restriction.');
    expectType($field($card, $status)['value'] === ['pending_review'] && $field($card, $source)['value'] === ['wp-import'], 'Import lost editorial status or did not record source.');
    expectType($field($local, $source) === $localSource, 'Import rewrote a local card source.');

    Hook::add('postUpdateCategoriesTypeSetsData', static function (int $id) use ($right): void {
        if ($id === $right) {
            throw new RuntimeException('fixture rollback');
        }
    }, 99);
    expectType($types->updateCategoriesTypeSetsData($right, [])->isFailure(), 'A failed assignment was reported successful.');
    expectType($types->getDirectCategoriesTypeSetsData($right) === [$new] && isset($rows('page', $page)[$new]), 'Failed assignment committed a partial change.');
    expectType((bool) $db->getOne('SELECT @@session.in_transaction'), 'Model committed the enclosing transaction.');
} finally {
    $db->query('ROLLBACK');
}
echo "lifecycle-types OK\n";
