<?php

use classes\plugins\SafeMySQL;
use classes\system\AdminCategoryGroups;
use classes\system\Constants;
use classes\system\Plugins;
use classes\system\SysClass;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep admin organization independent of the content tree
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$options = getopt('', ['test-root:']);
$root = isset($options['test-root']) && is_string($options['test-root']) ? realpath($options['test-root']) : false;
if (!$root || !is_file($root . '/inc/configuration.php')) {
    fwrite(STDERR, "Usage: php category-groups.php --test-root=/path/to/installed/test-copy\n");
    exit(2);
}
chdir($root);
define('PROJECT_ROOT_DIR', $root);
define('EE_CLI_RUN', true);
require $root . '/inc/bootstrap.php';
ee_bootstrap_runtime();

function expectGroup(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = SafeMySQL::gi();
$model = SysClass::getModelObject('admin', 'm_categories');
$db->query('START TRANSACTION');
try {
    $name = 'category-group-' . bin2hex(random_bytes(6));
    $lang = ENV_DEF_LANG;
    $db->query('INSERT INTO ?n SET ?u', Constants::CATEGORIES_TYPES_TABLE, ['name' => $name, 'language_code' => $lang]);
    $base = ['title' => $name, 'type_id' => (int) $db->insertId(), 'language_code' => $lang];
    $db->query('INSERT INTO ?n SET ?u', Constants::CATEGORIES_TABLE, $base);
    $parent = (int) $db->insertId();
    $db->query('INSERT INTO ?n SET ?u', Constants::CATEGORIES_TABLE, ['title' => $name . '-child', 'parent_id' => $parent] + $base);
    $child = (int) $db->insertId();
    $pageTitle = $name . ' status';
    $db->query('INSERT INTO ?n SET ?u', Constants::PAGES_TABLE, [
        'title' => $pageTitle, 'category_id' => $child, 'language_code' => $lang, 'search_enabled' => 0,
    ]);
    $page = (int) $db->insertId();
    $categoryRows = static fn() => $db->getAll('SELECT * FROM ?n WHERE category_id IN (?a) ORDER BY category_id', Constants::CATEGORIES_TABLE, [$parent, $child]);
    $pageRow = static fn() => $db->getRow('SELECT * FROM ?n WHERE page_id = ?i', Constants::PAGES_TABLE, $page);
    $originalCategories = $categoryRows();
    $originalPage = $pageRow();

    $first = AdminCategoryGroups::saveName($name)->getId();
    $second = AdminCategoryGroups::saveName($name . ' 2')->getId();
    expectGroup($first > 0 && $second > 0 && $first !== $second, 'Creating distinct groups failed.');
    expectGroup(AdminCategoryGroups::saveName(strtoupper($name))->getId() === $first, 'A duplicate group was created.');
    expectGroup(AdminCategoryGroups::saveName($name . ' 2', $first)->isFailure(), 'Renaming overwrote an existing group.');
    expectGroup(AdminCategoryGroups::saveName($name . ' renamed', $first)->isSuccess()
        && AdminCategoryGroups::names()[$first] === $name . ' renamed', 'Renaming a group failed.');
    expectGroup(AdminCategoryGroups::assign($child, $first)->isSuccess() && AdminCategoryGroups::assign($parent, $first)->isSuccess(),
        'Could not assign categories.');
    $filter = AdminCategoryGroups::listCondition($first);
    $list = $model->getCategoriesData('category_id ASC', $filter, 1, 1, $lang);
    expectGroup((int) $list['total_count'] === 2 && count($list['data']) === 1 && (int) $list['data'][0]['category_id'] === $child,
        'Pagination or count ignored the group.');
    $otherLanguage = $lang === 'EN' ? 'RU' : 'EN';
    expectGroup((int) $model->getCategoriesData(null, $filter, 0, 5, $otherLanguage)['total_count'] === 0, 'Group leaked into another language.');

    [$rootList] = Plugins::ee_showTablePrepareParams(['category_table_filter_parent_id' => '0'], [
        ['field' => 'parent_id', 'filterable' => true],
    ], [
        'parent_id' => ['type' => 'select', 'sql_field' => 'c.parent_id', 'null_value' => '0', 'options' => [['value' => 0, 'label' => 'Root']]],
    ], 'category_table');
    $groupedRootScope = AdminCategoryGroups::listCondition($first, 'c') . ' AND ' . $rootList['where'];
    $groupedRoots = $model->getAdminCategoriesList('p.title ASC', $groupedRootScope, 3, 10, $lang);
    expectGroup($groupedRoots['page'] === 1 && $groupedRoots['total_count'] === 1 && (int) $groupedRoots['data'][0]['category_id'] === $parent,
        'Root-only pagination or group scope is incorrect.');
    expectGroup($model->getAdminCategoriesList('', $groupedRootScope, 1, 10, $otherLanguage)['total_count'] === 0,
        'The paginated root scope crossed the language boundary.');

    $pages = SysClass::getModelObject('admin', 'm_pages');
    [$pageList] = Plugins::ee_showTablePrepareParams(['pages_table_filter_title' => $pageTitle, 'pages_table_filter_search_enabled' => '0'], [
        ['field' => 'title', 'filterable' => true],
        ['field' => 'search_enabled', 'filterable' => true],
    ], [
        'title' => ['type' => 'text', 'sql_field' => 'e.title'],
        'search_enabled' => ['type' => 'select', 'sql_field' => 'e.search_enabled', 'options' => [['value' => 0, 'label' => 'No']]],
    ], 'pages_table');
    $pageRows = $pages->getAdminPagesList('t.name ASC', $pageList['where'], 1, 10, $lang);
    expectGroup($pageRows['total_count'] === 1 && (int) $pageRows['data'][0]['page_id'] === $page,
        'The page title or zero search filter was lost.');
    expectGroup(AdminCategoryGroups::assign($child, $second)->isSuccess() && AdminCategoryGroups::assign($parent, 0)->isSuccess(), 'Moving categories failed.');
    $assignments = AdminCategoryGroups::assignments([$parent, $child]);
    expectGroup(count($assignments) === 1 && (int) $assignments[$child] === $second, 'Group assignments were not replaced.');
    expectGroup(AdminCategoryGroups::remove($second)->isSuccess() && !isset(AdminCategoryGroups::names()[$second]), 'Deleting a group failed.');
    $unassigned = AdminCategoryGroups::listCondition(0) . $db->parse(' AND category_id IN (?a)', [$parent, $child]);
    expectGroup((int) $model->getCategoriesData(null, $unassigned, 0, 1, $lang)['total_count'] === 2, 'Deleted group retained its assignments.');
    expectGroup($categoryRows() === $originalCategories && $pageRow() === $originalPage, 'Group edits changed actual content rows.');
} finally {
    $db->query('ROLLBACK');
}
echo "category-groups OK\n";
