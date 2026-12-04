<?php

use classes\system\Plugins;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep list conditions visible and verifiable
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/classes/system/plugins.php';

function expectTableState(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$columns = [
    ['field' => 'category_id', 'title' => 'ID', 'sorted' => 'ASC', 'sort_field' => 'c.category_id', 'default_sort' => true],
    ['field' => 'title', 'title' => 'Title', 'sorted' => 'ASC', 'filterable' => true, 'sort_field' => 'c.title'],
    ['field' => 'parent_id', 'title' => 'Parent', 'sorted' => 'ASC', 'filterable' => true, 'sort_field' => 'p.title'],
    ['field' => 'search_enabled', 'title' => 'Search', 'filterable' => true],
    ['field' => 'status', 'title' => 'Status', 'filterable' => true],
    ['field' => 'created_at', 'title' => 'Created', 'filterable' => true],
];
$options = static fn(string ...$values): array => array_map(static fn(string $value): array => ['value' => $value], $values);
$definitions = [
    'title' => ['sql_field' => 'c.title'],
    'parent_id' => ['type' => 'select', 'sql_field' => 'c.parent_id', 'null_value' => '0', 'options' => $options('', '0', '9')],
    'search_enabled' => ['type' => 'select', 'sql_field' => 'c.search_enabled', 'options' => $options('', '0', '1')],
    'status' => ['type' => 'select', 'sql_field' => 'c.status', 'multiple' => true, 'options' => $options('active', 'hidden')],
    'created_at' => ['type' => 'date', 'sql_field' => 'c.created_at'],
];
[$query, $filters, $sorting] = Plugins::ee_showTablePrepareParams([
    'category_table_filter_title' => 'status',
    'category_table_filter_parent_id' => '0',
    'category_table_filter_search_enabled' => '0',
    'category_table_filter_status' => ['hidden', 'unknown'],
    'category_table_filter_created_at' => '2024-02-29',
    'sort_parent_id' => 'DESC',
    'page' => '3',
    'rows_per_page' => '10',
], $columns, $definitions, 'category_table');

expectTableState(str_contains($query['where'], "`c`.`title` LIKE '%status%'"), 'Text search changed the searched value.');
expectTableState(str_contains($query['where'], '`c`.`parent_id` IS NULL'), 'Root categories must use IS NULL.');
expectTableState(str_contains($query['where'], "`c`.`search_enabled` = '0'"), 'A zero select value must be preserved.');
expectTableState($filters['status']['value'] === ['hidden'], 'Unknown status passed server validation.');
expectTableState(str_contains($query['where'], '2024-02-29 23:59:59'), 'The valid calendar date was discarded.');
expectTableState($query['order'] === '`p`.`title` DESC' && $sorting === ['parent_id' => 'DESC'], 'Sorting must use the visible parent name.');
expectTableState($query['start'] === 20 && $query['limit'] === 10 && $query['page'] === 3, 'Paging parameters disagree.');
$form = new ReflectionMethod(Plugins::class, 'generateFilterSection')->invoke(null, 'category_table', $filters, [
    'method' => 'get', 'history' => true, 'action' => '/admin/categories',
    'query' => ['language_code' => 'RU', 'group' => '0'], 'primary_filters' => ['title'],
], 3, 10, $sorting, []);
expectTableState(str_contains($form, 'method="get" action="/admin/categories"')
    && str_contains($form, 'name="language_code" value="RU"') && str_contains($form, 'name="group" value="0"'), 'The form lost its list scope.');
expectTableState(str_contains($form, 'data-remove-filter="category_table_filter_search_enabled" data-filter-value="0"')
    && !str_contains($form, '_old_filters'), 'The rendered filter state lost zero or exposed legacy definitions.');

[$query, $filters] = Plugins::ee_showTablePrepareParams([
    'category_table_filter_title' => '0',
    'category_table_filter_created_at' => '2025-02-29',
    'sort_search_enabled' => 'DESC',
    'page' => '0',
    'rows_per_page' => '1000',
], $columns, $definitions, 'category_table');
expectTableState(str_contains($query['where'], "LIKE '%0%'") && $filters['created_at']['value'] === '', 'Zero or invalid date handled incorrectly.');
expectTableState($query['order'] === '`c`.`category_id` ASC' && $query['page'] === 1 && $query['limit'] === 25, 'Invalid sorting or paging skipped the defaults.');

[, $legacy] = Plugins::ee_showTablePrepareParams([
    'category_table_table_name' => 'category_table',
    'category_table_old_filters' => json_encode(['status' => ['type' => 'select', 'multiple' => true, 'value' => ['active']]], JSON_THROW_ON_ERROR),
], $columns);
expectTableState($legacy['status']['value'] === [], 'Omitting a multi-select did not clear the legacy value.');

$header = new ReflectionMethod(Plugins::class, 'generateTableHeader')->invoke(null, 'category_table', $columns, ['parent_id' => 'DESC']);
expectTableState(str_contains($header, 'data-sort-field="title"') && str_contains($header, 'data-sort-field="parent_id"'), 'Switching to another sortable column became impossible.');
expectTableState(substr_count($header, 'aria-sort=') === 1 && str_contains($header, 'aria-sort="descending"'), 'The active sort is not announced correctly.');

echo "admin-table-state OK\n";
