<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent prove portability against distinct disposable installations
use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\ContentBindingService;
use classes\system\ContentModelPackage;
use classes\system\ContentModelKeys;
use classes\system\Hook;
use classes\system\SysClass;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function check(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function child(array $command, string $cwd, bool $expectSuccess = true): mixed {
    $pipes = [];
    $p = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    check(is_resource($p), 'Cannot launch PHP subprocess.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    check(($code === 0) === $expectSuccess, "Unexpected exit $code: $error $output");
    return $expectSuccess ? json_decode($output, true, flags: JSON_THROW_ON_ERROR) : $error;
}

function inspectInstallation(string $root, string $operation, string $value = ''): mixed {
    return child([PHP_BINARY, __FILE__, '--worker', $root, $operation, $value], $root);
}

function worker(string $root, string $operation, string $value): mixed {
    chdir($root);
    define('PROJECT_ROOT_DIR', $root);
    require $root . '/inc/startup.php';
    require $root . '/inc/bootstrap.php';
    ob_start();
    ee_bootstrap_runtime();
    ob_end_clean();
    if ($operation === 'identity') {
        return SafeMySQL::gi()->getRow('SELECT DATABASE() AS db, @@hostname AS host, @@port AS port');
    }
    if ($operation === 'rename-and-reuse') {
        $db = SafeMySQL::gi();
        $db->query('START TRANSACTION');
        try {
            $name = 'Portable key ' . bin2hex(random_bytes(5));
            $insert = function () use ($db, $name): int {
                $db->query('INSERT INTO ?n SET language_code = ?s, name = ?s', Constants::PROPERTY_SETS_TABLE, 'RU', $name);
                return (int) $db->insertId();
            };
            $first = $insert();
            $candidate = ContentModelKeys::forIds('RU', 'property_sets', [$first], false)[$first];
            check(SysClass::getOption(ContentModelKeys::option('RU', 'property_sets', $first)) === false, 'Read-only key preview wrote to storage.');
            check(ContentModelKeys::forIds('RU', 'property_sets', [$first])[$first] === $candidate, 'First key differs from preview.');
            $db->query('UPDATE ?n SET name = ?s WHERE set_id = ?i', Constants::PROPERTY_SETS_TABLE, $name . ' renamed', $first);
            $second = $insert();
            $newKey = ContentModelKeys::forIds('RU', 'property_sets', [$second])[$second];
            check($newKey !== $candidate && ContentModelKeys::resolve('RU', 'property_sets', $candidate) === $first
                && ContentModelKeys::resolve('RU', 'property_sets', $newKey) === $second, 'Reusing a display name reused a registered key.');
        } finally {
            $db->query('ROLLBACK');
        }
        return true;
    }
    if ($operation === 'reserve-target-ids') {
        $sourceIds = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        $db = SafeMySQL::gi();
        foreach (['category_id' => Constants::CATEGORIES_TABLE, 'property_id' => Constants::PROPERTIES_TABLE, 'set_id' => Constants::PROPERTY_SETS_TABLE] as $column => $table) {
            $sourceId = $sourceIds[$column] ?? null;
            check(is_int($sourceId) && $sourceId > 0, "Invalid source $column.");
            // Raise only the disposable target's allocator. An upgraded source may already contain arbitrary IDs.
            $last = (int) $db->getOne('SELECT MAX(?n) FROM ?n', $column, $table);
            $next = (int) $db->getOne('SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?s', $table);
            check($next > 0, "Missing target allocator for $column.");
            $required = max($last, $sourceId) + 1;
            if ($next < $required) {
                $db->query('ALTER TABLE ?n AUTO_INCREMENT = ?i', $table, $required);
            }
        }
        return true;
    }
    if ($operation === 'fail-during-write') {
        Hook::add('afterUpdateCategoryData', static function (): void {
            throw new RuntimeException('model-test injected failure');
        }, 1);
        try {
            (new ContentModelPackage('RU'))->run('apply', fixture('rollback', false));
        } catch (Throwable $e) {
            check(str_contains($e->getMessage(), 'model-test injected failure'), 'Unexpected rollback cause: ' . $e->getMessage());
            return true;
        }
        throw new RuntimeException('Expected mid-apply failure was ignored.');
    }
    $binding = array_column(ContentBindingService::listBindings('RU'), null, 'key')['site.contacts.phone'] ?? null;
    if ($operation === 'binding') {
        return $binding;
    }
    if ($operation === 'portable-address') {
        return [
            'set_id' => ContentModelKeys::resolve('RU', 'property_sets', 'modeltest.set'),
            'property_id' => ContentModelKeys::resolve('RU', 'properties', 'modeltest.details'),
        ];
    }
    if ($operation === 'live-field-state') {
        $db = SafeMySQL::gi();
        $schema = $db->getRow('SELECT t.fields, t.schema_version, p.default_values FROM ?n p JOIN ?n t ON t.type_id = p.type_id WHERE p.property_id = ?i',
            Constants::PROPERTIES_TABLE, Constants::PROPERTY_TYPES_TABLE, $binding['property_id']);
        $values = $db->getOne("SELECT property_values FROM ?n WHERE property_id = ?i AND set_id = ?i AND entity_id = ?i AND entity_type = 'category' AND language_code = 'RU'",
            Constants::PROPERTY_VALUES_TABLE, $binding['property_id'], $binding['set_id'], $binding['category_id']);
        $sibling = $db->getOne('SELECT default_values FROM ?n WHERE property_id = ?i', Constants::PROPERTIES_TABLE,
            ContentModelKeys::resolve('RU', 'properties', 'modeltest.required'));
        return [
            'version' => (int) $schema['schema_version'], 'fields' => json_decode($schema['fields'], true, flags: JSON_THROW_ON_ERROR),
            'defaults' => array_column(json_decode($schema['default_values'], true, flags: JSON_THROW_ON_ERROR), null, 'uid'),
            'values' => array_column(json_decode($values, true, flags: JSON_THROW_ON_ERROR), null, 'uid'),
            'sibling' => array_column(json_decode($sibling, true, flags: JSON_THROW_ON_ERROR), null, 'uid'),
        ];
    }
    check($operation === 'set' && is_array($binding), 'Test binding unavailable.');
    $result = SysClass::getModelObject('admin', 'm_properties')->updatePropertiesValueEntities([
        'entity_type' => 'category', 'entity_id' => $binding['category_id'], 'set_id' => $binding['set_id'],
        'property_id' => $binding['property_id'], 'fields' => [['uid' => 'phone', 'type' => 'phone', 'value' => $value]],
    ], 'RU');
    check($result->isSuccess(), $result->getMessage());
    return ContentBindingService::read('site.contacts.phone', 'RU');
}

function fixture(string $prefix, bool $bind): array {
    $type = "$prefix.contact";
    $property = "$prefix.details";
    $set = "$prefix.set";
    $root = "$prefix.root";
    $child = "$prefix.child";
    $owner = "$prefix.owner";
    return [
        'schema' => 'ee_content_model', 'version' => 1, 'language_code' => 'RU',
        'property_types' => [$type => [
            'name' => "$prefix contact fields", 'description' => null, 'status' => 'active',
            'fields' => [['uid' => 'phone', 'type' => 'phone'], ['uid' => 'hours', 'type' => 'repeatable-group']],
        ]],
        'properties' => [$property => [
            'type' => $type, 'name' => "$prefix details", 'status' => 'active', 'description' => null, 'sort' => 100,
            'entity_type' => 'all', 'is_multiple' => 0, 'is_required' => 0, 'search_enabled_default' => 0,
            'default_values' => [
                ['uid' => 'phone', 'type' => 'phone', 'default' => '+70000000000'],
                ['uid' => 'hours', 'type' => 'repeatable-group', 'fields' => [['uid' => 'day', 'type' => 'text', 'label' => 'Day']], 'default' => []],
            ]
        ]],
        'property_sets' => [$set => ['name' => "$prefix set", 'description' => null]],
        'category_types' => [
            $child => ['name' => "$prefix child", 'description' => null, 'parent' => $root],
            $root => ['name' => "$prefix root", 'description' => null, 'parent' => null],
        ],
        'owners' => [$owner => ['name' => "$prefix owner", 'type' => $child, 'parent' => null]],
        'set_properties' => [$set => [$property]], 'category_type_sets' => [$root => [$set]], 'role_sets' => ['user' => [$set]],
        'bindings' => $bind ? ['site.contacts.phone' => ['owner' => $owner, 'set' => $set, 'property' => $property, 'field_uid' => 'phone']] : [],
    ];
}

function cli(string $root, string $command, array $args = [], bool $success = true): mixed {
    return child([PHP_BINARY, $root . '/inc/cli.php', $command, ...$args], $root, $success);
}

function packageCommand(string $root, string $command, array $doc, string $file, bool $success = true): mixed {
    check(file_put_contents($file, json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) !== false, 'Could not write test package.');
    return cli($root, "content:model-$command", [$file], $success);
}

if (($argv[1] ?? '') === '--worker') {
    echo json_encode(worker($argv[2], $argv[3], $argv[4]), JSON_THROW_ON_ERROR);
    exit;
}
$file = $createdDir = null;
try {
    check($argc === 3, 'Usage: php tests/model-package.php <disposable RU installation A> <disposable RU installation B>');
    $source = realpath($argv[1]);
    $target = realpath($argv[2]);
    check($source && $target && $source !== $target && is_file("$source/inc/cli.php") && is_file("$target/inc/cli.php"), 'Two installed directory roots required.');
    check(inspectInstallation($source, 'identity') !== inspectInstallation($target, 'identity'), 'Two distinct disposable databases required.');
    check(inspectInstallation($source, 'binding') === null && inspectInstallation($target, 'binding') === null, 'Both installations must start without site.contacts.phone.');
    check(inspectInstallation($target, 'rename-and-reuse') === true, 'Portable key rename check failed.');
    $dir = "$source/agent_temp";
    if (!is_dir($dir)) {
        check(mkdir($dir, 0700), 'Cannot create test scratch directory.');
        $createdDir = $dir;
    }
    $file = tempnam($dir, 'model-');
    check(is_string($file) && dirname($file) === realpath($dir), 'Cannot create test file.');
    $seed = fixture('modeltest', true);
    // Saving a historical positional type preserves the public UID of a bound property.
    $seed['property_types']['modeltest.contact']['fields'][0]['uid'] = 'legacy_0';
    $seed['properties']['modeltest.details']['default_values'][0]['type_uid'] = 'legacy_0';
    packageCommand($source, 'apply', $seed, $file);
    $a = inspectInstallation($source, 'binding');
    check(is_array($a), 'Source binding missing after apply.');
    packageCommand($target, 'apply', fixture('ballast', false), $file);
    check(inspectInstallation($target, 'reserve-target-ids', json_encode($a, JSON_THROW_ON_ERROR)) === true, 'Could not reserve distinct target IDs.');
    $sourcePhone = '+71000000001';
    $targetPhone = '+72000000002';
    check(inspectInstallation($source, 'set', $sourcePhone) === $sourcePhone, 'Source phone save failed.');
    $export = cli($source, 'content:model-export', ['--lang=RU']);
    check(!str_contains(json_encode($export), $sourcePhone), 'Live value leaked into package.');
    check($export['properties']['modeltest.details']['default_values'] == $seed['properties']['modeltest.details']['default_values'], 'Composite schema lost UIDs or defaults.');
    $plan = packageCommand($target, 'plan', $export, $file);
    check($plan['changes'] !== [] && inspectInstallation($target, 'binding') === null, 'Plan mutated target or failed to list changes.');
    check(packageCommand($target, 'apply', $export, $file)['changes'] === $plan['changes'], 'Plan and apply diverged.');
    $b = inspectInstallation($target, 'binding');
    foreach (['category_id', 'set_id', 'property_id'] as $id) {
        check($b[$id] > $a[$id], "Expected target $id ({$b[$id]}) above source ({$a[$id]}).");
    }
    $read = fn() => cli($target, 'content:read', ['site.contacts.phone', '--lang=RU'])['data']['value'];
    check($read() === '+70000000000', 'Target did not resolve inherited binding/default.');
    check(inspectInstallation($target, 'set', $targetPhone) === $targetPhone, 'Target phone save failed.');
    check(packageCommand($target, 'apply', $export, $file)['changes'] === [] && $read() === $targetPhone, 'Reapply changed live data or definitions.');
    $bad = $seed;
    $bad['property_sets']['test.must-rollback'] = ['name' => 'Must roll back', 'description' => null];
    $bad['bindings']['site.contacts.phone']['field_uid'] = 'missing';
    packageCommand($target, 'apply', $bad, $file, false);
    $drop = $seed;
    array_shift($drop['property_types']['modeltest.contact']['fields']);
    packageCommand($target, 'plan', $drop, $file, false);
    $duplicateSlot = $seed;
    $duplicateSlot['properties']['modeltest.details']['default_values'][] = ['uid' => 'office_phone', 'type_uid' => 'legacy_0', 'type' => 'phone'];
    packageCommand($target, 'plan', $duplicateSlot, $file, false);
    $badSlot = $seed;
    $badSlot['properties']['modeltest.details']['default_values'][0]['type_uid'] = 'hours';
    packageCommand($target, 'plan', $badSlot, $file, false);
    $collision = $seed;
    $collision['property_sets']['foreign.key'] = $seed['property_sets']['modeltest.set'];
    packageCommand($target, 'apply', $collision, $file, false);
    $rename = $seed;
    $rename['properties']['modeltest.details']['name'] = 'Renamed contact details';
    check(count(packageCommand($target, 'apply', $rename, $file)['changes']) === 1, 'Rename should update one record.');
    check(inspectInstallation($target, 'binding') === $b && $read() === $targetPhone, 'Rename changed the local IDs or value.');
    $remove = $seed;
    unset($remove['set_properties']['modeltest.set']);
    $remove['remove']['set_properties']['modeltest.set'] = ['modeltest.details'];
    packageCommand($target, 'plan', $remove, $file, false);
    $role = $rename;
    $role['role_sets']['manager'] = ['modeltest.set'];
    packageCommand($target, 'apply', $role, $file);
    unset($role['role_sets']['manager']);
    $role['remove']['role_sets']['manager'] = ['modeltest.set'];
    $removalPlan = packageCommand($target, 'plan', $role, $file)['changes'];
    check(count($removalPlan) === 1 && $removalPlan[0]['op'] === 'remove', 'Explicit removal missing from plan.');
    check(packageCommand($target, 'apply', $role, $file)['changes'] === $removalPlan, 'Explicit removal did not match plan.');
    check(inspectInstallation($target, 'fail-during-write') === true, 'Failed to exercise rollback.');
    $after = cli($target, 'content:model-export', ['--lang=RU']);
    check(!array_filter($after['properties'], fn($row) => $row['name'] === 'rollback details'), 'Transaction left definitions after a mid-apply failure.');
    check(isset($after['properties']['modeltest.details']) && $after['properties']['modeltest.details']['name'] === 'Renamed contact details', 'Export lost the key after rename.');
    check(!isset($after['property_sets']['test.must-rollback']) && !isset($after['property_sets']['foreign.key']) && $read() === $targetPhone, 'Rejected package modified the target.');
    check(in_array('modeltest.set', $after['role_sets']['user'], true) && isset($after['owners']['ballast.owner']), 'Assignment or target-only owner lost.');
    foreach ([[$source, $a], [$target, $b]] as [$installation, $binding]) {
        $address = inspectInstallation($installation, 'portable-address');
        check($address['set_id'] === $binding['set_id'] && $address['property_id'] === $binding['property_id'],
            'Portable keys did not resolve to the binding on their own installation.');
        $inventory = cli($installation, 'content:inventory', ['--lang=RU']);
        $inherited = array_filter($inventory['effective_category_type_sets'], fn($row) => $row['type_key'] === 'modeltest.child' && $row['set_key'] === 'modeltest.set');
        $assignment = array_values($inherited)[0] ?? [];
        check(($assignment['inherited'] ?? false) && $assignment['assigned_at'] === ['modeltest.root'],
            'Inventory did not explain the inherited assignment.');
    }
    $sibling = $rename;
    $sibling['properties']['modeltest.required'] = array_replace($sibling['properties']['modeltest.details'],
        ['name' => 'A required sibling', 'is_required' => 1]);
    packageCommand($target, 'apply', $sibling, $file);
    $before = inspectInstallation($target, 'live-field-state');
    $evolution = $rename;
    $evolution['property_types']['modeltest.contact']['fields'][] = ['uid' => 'availability', 'type' => 'text'];
    $evolution['properties']['modeltest.details']['default_values'][] = ['uid' => 'availability', 'type' => 'text',
        'label' => 'Availability', 'default' => 'On request', 'required' => 0];
    $invalid = $evolution;
    $invalid['properties']['modeltest.details']['default_values'][2]['required'] = 1;
    packageCommand($target, 'apply', $invalid, $file, false);
    $preview = packageCommand($target, 'plan', $evolution, $file);
    $impact = $preview['impact'][0];
    check($impact['added_field_uids'] === ['availability'] && $impact['properties_count'] === 2 && $impact['values_count'] >= 1
        && inspectInstallation($target, 'live-field-state') === $before, 'Evolution dry-run changed stored data or reported incorrect impact.');
    $applied = packageCommand($target, 'apply', $evolution, $file);
    $live = inspectInstallation($target, 'live-field-state');
    check($applied['changes'] === $preview['changes'] && $applied['impact'] === $preview['impact']
        && $live['version'] === $before['version'] + 1 && $live['values']['phone'] === $before['values']['phone']
        && $live['values']['availability']['value'] === 'On request' && $live['defaults']['availability']['label'] === 'Availability'
        && (int) $live['sibling']['availability']['required'] === 0 && $read() === $targetPhone, 'Lifecycle rebuild changed an old value or skipped a new optional field.');
    $repeat = packageCommand($target, 'plan', $evolution, $file);
    check($repeat['changes'] === [] && $repeat['impact'] === [], 'Applied additive evolution has a nonempty second plan.');
    echo "PASS: two databases, different IDs, stable UID, inherited binding, role, additive apply, preserved live values, conflicts.\n";
} finally {
    if (is_string($file) && is_file($file)) {
        unlink($file);
    }
    if ($createdDir !== null) {
        rmdir($createdDir);
    }
}
