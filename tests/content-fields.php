<?php

use classes\system\ContentApiService;
use classes\system\PropertyFieldContract;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent preserve property values when patching by UID
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$classes = dirname(__DIR__) . '/classes/system/';
require_once is_file($classes . 'sysclass.php') ? $classes . 'sysclass.php' : $classes . 'SysClass.php';
require_once $classes . 'OperationResult.php';
require_once $classes . 'PropertyFieldContract.php';
require_once $classes . 'ContentApiService.php';

function expectFields(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$definitions = [
    ['uid' => 'sku', 'type' => 'text', 'default' => 'default'],
    ['uid' => 'price', 'type' => 'number', 'required' => 1],
    ['uid' => 'color', 'type' => 'select', 'options' => [['key' => 'red', 'label' => 'Red']], 'default' => ['red']],
];
$existing = [
    ['uid' => 'price', 'type' => 'number', 'value' => '125'],
    ['uid' => 'sku', 'type' => 'text', 'value' => 'A&amp;amp;B'],
    ['uid' => 'color', 'type' => 'select', 'value' => []],
];
$patch = [['uid' => 'price', 'value' => 0]];
$merged = PropertyFieldContract::normalizeValueFieldsForStorage($patch, $definitions, [], [], $existing);
expectFields(array_column($merged, 'value', 'uid') === ['sku' => 'A&amp;amp;B', 'price' => '0', 'color' => []], 'Sparse patch changed a sibling or lost zero.');
expectFields($merged === PropertyFieldContract::normalizeValueFieldsForStorage($patch, $definitions, [], [], $merged), 'Repeating a patch changed stored values.');
$legacy = [['type' => 'text', 'value' => 'old'], ['type' => 'number', 'value' => '15']];
$runtime = PropertyFieldContract::buildRuntimeFields($definitions, $legacy);
expectFields($runtime[0]['value'] === 'old' && $runtime[1]['value'] === '15', 'UID-less legacy positions lost.');
$runtime = PropertyFieldContract::buildRuntimeFields($definitions, [$existing[0], $existing[2]]);
expectFields($runtime[0]['value'] === 'default' && $runtime[1]['value'] === '125' && $runtime[2]['value'] === [], 'Named stored field used for another UID or empty selection restored.');

$types = [['uid' => 'sku', 'type' => 'text'], ['uid' => 'price', 'type' => 'number']];
$defaults = PropertyFieldContract::normalizeDefaultFieldsForStorage(
    [['uid' => 'price', 'type' => 'number', 'default' => '90']], $types, [],
    [['uid' => 'retired', 'type' => 'text', 'default' => 'wrong']]
);
expectFields(array_column($defaults, 'default', 'uid') === ['sku' => '', 'price' => '90'], 'Foreign definition substituted by position.');
$mixedTypes = [['type' => 'text'], ['uid' => 'price', 'type' => 'number'], ['type' => 'text']];
$oldDefaults = [
    ['uid' => 'old_sku', 'type' => 'text', 'default' => 'first'],
    ['uid' => '', 'type' => 'number', 'default' => '5'],
    ['uid' => 'old_label', 'type' => 'text', 'default' => 'last'],
];
$updated = PropertyFieldContract::normalizeDefaultFieldsForStorage([['uid' => 'old_label', 'type' => 'text', 'default' => 'changed']], $mixedTypes, [], $oldDefaults);
expectFields(array_column($updated, 'default', 'uid') === ['old_sku' => 'first', 'price' => '5', 'old_label' => 'changed'], 'Mixed legacy schema lost a property UID, a default, or its named slot.');

$schema = PropertyFieldContract::buildRuntimeFields($definitions);
$valid = static fn(array $fields, bool $creating = false) => PropertyFieldContract::validateApiFields($fields, $schema, $creating, [])->isSuccess();
expectFields($valid($patch, true), 'Zero failed required number.');
expectFields($valid([['uid' => 'sku', 'value' => 'A']]), 'Patch of unrelated field failed.');
expectFields(!$valid([], true), 'Missing required field on create accepted.');
foreach ([
    [['value' => 'x']],
    [['uid' => 'unknown', 'value' => 1]],
    [$patch[0], $patch[0]],
    [['uid' => 'price', 'type' => 'text', 'value' => 1]],
    [['uid' => 'price', 'value' => '']],
    [['uid' => 'price', 'value' => 'not numeric']],
    [['uid' => 'price', 'value' => [1, 2]]],
    [['uid' => 'sku']],
    [['uid' => 'color', 'value' => ['blue']]],
] as $fields) {
    expectFields(!$valid($fields), 'Invalid fields accepted: ' . json_encode($fields));
}

$group = PropertyFieldContract::buildRuntimeFields([[
    'uid' => 'prices', 'type' => 'repeatable-group', 'fields' => [
        ['uid' => 'amount', 'type' => 'number', 'required' => 1],
        ['uid' => 'period', 'type' => 'date-range'],
    ],
]]);
$validGroup = static fn(array $values) => PropertyFieldContract::validateApiFields([
    ['uid' => 'prices', 'value' => [['values' => $values]]],
], $group, false, [])->isSuccess();
expectFields($validGroup(['amount' => 0, 'period' => ['from' => '01.06', 'to' => '15.06']]), 'Group rejected valid child values.');
expectFields(!$validGroup(['amount' => 'bad']) && !$validGroup(['amount' => 1, 'other' => 2]) && !$validGroup([]), 'Invalid group row accepted.');
foreach ([
    ['date', '2028-02-29', '2026-02-29'],
    ['time', '23:59:01.250', '23:62'],
    ['datetime-local', '2026-04-04T11:25', '2026-04-35T11:25'],
] as [$type, $good, $bad]) {
    $definition = PropertyFieldContract::buildRuntimeFields([['uid' => 'when', 'type' => $type]]);
    $validate = static fn($value) => PropertyFieldContract::validateApiFields([['uid' => 'when', 'value' => $value]], $definition, false, [])->isSuccess();
    expectFields($validate($good) && !$validate($bad), 'Invalid calendar or time validation: ' . $type);
}

$mixedType = PropertyFieldContract::normalizeTypeFields(['text', ['type' => 'number', 'uid' => 'amount']]);
expectFields(array_column($mixedType, 'uid') === ['legacy_0', 'amount'], 'Mixed legacy type list dropped a named field.');
$legacyNames = [['uid' => 'phone', 'type' => 'text', 'default' => '111'], ['uid' => 'office', 'type' => 'text', 'default' => 'R']];
$owned = PropertyFieldContract::normalizeDefaultFieldsForStorage($legacyNames, ['text', 'text'], [], $legacyNames);
$reordered = [['uid' => 'legacy_1', 'type' => 'text'], ['uid' => 'legacy_0', 'type' => 'text']];
$mapped = PropertyFieldContract::normalizeDefaultFieldsForStorage($owned, $reordered, [], $owned);
expectFields(array_column($mapped, 'default', 'uid') === ['office' => 'R', 'phone' => '111'], 'Making legacy type UIDs explicit broke property-owned UIDs.');
expectFields($mapped === PropertyFieldContract::normalizeDefaultFieldsForStorage($mapped, $reordered, [], $mapped), 'Rebuilding the reordered legacy schema is unstable.');
expectFields(PropertyFieldContract::sameStoredValue(['value' => '0', 'type' => 'text'], ['type' => 'text', 'value' => '0'])
    && !PropertyFieldContract::sameStoredValue(['01', '0'], ['0', '01'])
    && !PropertyFieldContract::sameStoredValue(['value' => '0'], ['value' => 0]), 'JSON object ordering or strict scalar comparison is incorrect.');
$htmlDefault = PropertyFieldContract::normalizeDefaultFieldsForStorage([['uid' => 'sample', 'type' => 'text', 'default' => 'A&amp;amp;B']]);
$storedDefault = PropertyFieldContract::normalizeDefaultFieldsForStorage($htmlDefault, [], [], $htmlDefault);
expectFields($storedDefault === $htmlDefault && PropertyFieldContract::rebuildStoredValues([], [], $storedDefault)[0]['value'] === 'A&amp;B', 'Rebuild decoded a stored default twice.');

$choices = [['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => 'B']];
$repeatable = ['is_multiple' => 1];
$multiFields = [
    ['type' => 'checkbox', 'uid' => 'boxes', 'options' => $choices, 'default' => ['a', 'b']],
    ['type' => 'select', 'uid' => 'select', 'multiple' => 1, 'options' => $choices],
    ['type' => 'select', 'uid' => 'single', 'multiple' => 0, 'options' => $choices],
    ['type' => 'file', 'uid' => 'images'],
];
$grouped = [['a', 'b'], [], ['b']];
$rowValues = ['boxes' => $grouped, 'select' => $grouped, 'single' => ['a', '', 'a'], 'images' => ['12', '', '12']];
$submitted = [];
foreach ($rowValues as $uid => $value) {
    $submitted[] = ['uid' => $uid, 'value' => $value];
}
$multiDefaults = PropertyFieldContract::normalizeDefaultFieldsForStorage($multiFields, [], $repeatable);
$saved = PropertyFieldContract::normalizeValueFieldsForStorage($submitted, $multiDefaults, [], $repeatable);
$multiRuntime = PropertyFieldContract::buildRuntimeFields($multiDefaults, $saved, [], $repeatable);
expectFields(array_column($multiRuntime, 'value', 'uid') === $rowValues, 'Composite choices or repeated file IDs lost their original slot.');
expectFields(PropertyFieldContract::validateApiFields($submitted, $multiRuntime, false, [])->isSuccess(), 'API rejected the canonical composite value.');
$newRuntime = PropertyFieldContract::buildRuntimeFields($multiDefaults, [], [], $repeatable);
expectFields($newRuntime[0]['value'] === [['a', 'b']] && $newRuntime[2]['field_multiple'] === 0, 'Property repeatability changed the default selection or the field cardinality.');
$groupDefinition = [['uid' => 'offers', 'type' => 'repeatable-group', 'fields' => [['uid' => 'cost', 'type' => 'number']]]];
$singleGroup = PropertyFieldContract::normalizeDefaultFieldsForStorage($groupDefinition);
$repeatGroup = PropertyFieldContract::normalizeDefaultFieldsForStorage($groupDefinition, [], $repeatable);
$offerRows = [['values' => ['cost' => '0']], ['values' => ['cost' => '29']]];
$singleStored = [['uid' => 'offers', 'type' => 'repeatable-group', 'value' => $offerRows]];
$asRepeat = PropertyFieldContract::rebuildStoredValues($singleStored, $singleGroup, $repeatGroup);
expectFields($asRepeat[0]['value'] === [$offerRows], 'Group rows were split between parent items after enabling repeatability.');
expectFields(PropertyFieldContract::rebuildStoredValues($asRepeat, $repeatGroup, $singleGroup) === $singleStored, 'Disabling repeatability lost the rows of the first parent.');

// Use a root without application models to exercise the real model factory.
define('ENV_SITE_PATH', __DIR__ . '/');
define('ENV_APP_DIRECTORY', 'app');
define('ENV_DIRSEP', DIRECTORY_SEPARATOR);
$missingModelError = null;
try {
    new ContentApiService();
} catch (RuntimeException $error) {
    $missingModelError = $error->getMessage();
}
expectFields(str_contains($missingModelError ?? '', 'm_pages'), 'Content API did not identify the missing model.');

echo "content-fields OK\n";
