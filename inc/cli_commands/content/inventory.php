<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent discover reusable definitions without reading object values
use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\ContentBindingService;
use classes\system\ContentModelKeys;
use classes\system\PropertyFieldContract;

if (PHP_SAPI !== 'cli' || !defined('EE_CLI_RUN')) {
    http_response_code(404);
    exit;
}

$langOption = $eeCliOptions['lang'] ?? null;
if ($eeCliArgs !== [] || array_diff(array_keys($eeCliOptions), ['lang']) || ($langOption !== null && !is_string($langOption))) {
    fwrite(STDERR, "Usage: php inc/cli.php content:inventory [--lang=RU]" . PHP_EOL);
    return 2;
}
$language = strtoupper(trim($langOption ?? ee_get_default_content_lang_code()));
if (!in_array($language, ee_get_content_lang_codes(), true)) {
    fwrite(STDERR, "Unknown content language. Available: " . implode(', ', ee_get_content_lang_codes()) . PHP_EOL);
    return 2;
}

try {
    $db = SafeMySQL::gi();
    $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->query('START TRANSACTION READ ONLY');
    $types = $db->getAll(
        'SELECT type_id, name, status, fields FROM ?n WHERE language_code = ?s ORDER BY type_id',
        Constants::PROPERTY_TYPES_TABLE, $language
    );
    foreach ($types as $index => $type) {
        $types[$index]['fields'] = PropertyFieldContract::normalizeTypeFields($type['fields']);
    }

    $inventory = [
        'language_code' => $language,
        'bindings' => ContentBindingService::listBindings($language),
        'property_types' => $types,
        'properties' => $db->getAll(
            'SELECT property_id, name, type_id, entity_type, status, is_required, is_multiple
             FROM ?n WHERE language_code = ?s ORDER BY property_id',
            Constants::PROPERTIES_TABLE, $language
        ),
        'property_sets' => $db->getAll(
            'SELECT set_id, name FROM ?n WHERE language_code = ?s ORDER BY set_id',
            Constants::PROPERTY_SETS_TABLE, $language
        ),
        'set_properties' => $db->getAll(
            'SELECT link.set_id, link.property_id FROM ?n link JOIN ?n s ON s.set_id = link.set_id
             WHERE s.language_code = ?s ORDER BY link.set_id, link.property_id',
            Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, Constants::PROPERTY_SETS_TABLE, $language
        ),
        'category_types' => $db->getAll(
            'SELECT type_id, parent_type_id, name FROM ?n WHERE language_code = ?s ORDER BY type_id',
            Constants::CATEGORIES_TYPES_TABLE, $language
        ),
        'direct_category_type_sets' => $db->getAll(
            'SELECT link.type_id, link.set_id FROM ?n link JOIN ?n t ON t.type_id = link.type_id
             WHERE t.language_code = ?s ORDER BY link.type_id, link.set_id',
            Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE, Constants::CATEGORIES_TYPES_TABLE, $language
        ),
        'role_sets' => $db->getAll(
            'SELECT link.role_id, link.set_id FROM ?n link JOIN ?n s ON s.set_id = link.set_id
             WHERE s.language_code = ?s ORDER BY link.role_id, link.set_id',
            Constants::USER_ROLE_TO_PROPERTY_SET_TABLE, Constants::PROPERTY_SETS_TABLE, $language
        ),
    ];
    $keys = [];
    $registered = $db->getIndCol('option_key', 'SELECT option_key, option_value FROM ?n WHERE option_key LIKE ?s',
        Constants::GLOBAL_OPTIONS, "content.model.$language.%");
    foreach (['property_types' => 'type_id', 'properties' => 'property_id', 'property_sets' => 'set_id', 'category_types' => 'type_id'] as $section => $idField) {
        $keys[$section] = ContentModelKeys::forIds($language, $section, array_column($inventory[$section], $idField), false);
        foreach ($inventory[$section] as &$row) {
            $id = (int) $row[$idField];
            $row['key'] = $keys[$section][$id];
            $row['key_state'] = isset($registered[ContentModelKeys::option($language, $section, $id)]) ? 'registered' : 'proposed';
            if ($section === 'properties') {
                $row['type_key'] = $keys['property_types'][$row['type_id']];
            } elseif ($section === 'category_types') {
                $row['parent_type_key'] = $keys['category_types'][$row['parent_type_id'] ?? 0] ?? null;
            }
        }
        unset($row);
    }
    foreach ($inventory['set_properties'] as &$link) {
        $link['set_key'] = $keys['property_sets'][$link['set_id']];
        $link['property_key'] = $keys['properties'][$link['property_id']];
    }
    unset($link);
    $direct = [];
    foreach ($inventory['direct_category_type_sets'] as &$link) {
        $link['type_key'] = $keys['category_types'][$link['type_id']];
        $link['set_key'] = $keys['property_sets'][$link['set_id']];
        $direct[$link['type_id']][] = $link;
    }
    unset($link);
    $roleKeys = ContentModelKeys::forIds($language, 'roles', array_column($inventory['role_sets'], 'role_id'), false);
    foreach ($inventory['role_sets'] as &$link) {
        $link['set_key'] = $keys['property_sets'][$link['set_id']];
        $link['role_key'] = $roleKeys[$link['role_id']];
    }
    unset($link);
    $ownerKeys = ContentModelKeys::forIds($language, 'owners', array_column($inventory['bindings'], 'category_id'), false);
    foreach ($inventory['bindings'] as &$binding) {
        $binding['owner_key'] = $ownerKeys[$binding['category_id']];
        $binding['set_key'] = $keys['property_sets'][$binding['set_id']];
        $binding['property_key'] = $keys['properties'][$binding['property_id']];
    }
    unset($binding);
    $parents = array_column($inventory['category_types'], 'parent_type_id', 'type_id');
    $inventory['effective_category_type_sets'] = [];
    foreach ($keys['category_types'] as $typeId => $typeKey) {
        $seen = [];
        $sources = [];
        for ($ancestor = $typeId; $ancestor > 0; $ancestor = (int) $parents[$ancestor]) {
            if (isset($seen[$ancestor]) || !array_key_exists($ancestor, $parents)) {
                throw new DomainException("Invalid category type hierarchy at $typeKey.");
            }
            $seen[$ancestor] = true;
            foreach ($direct[$ancestor] ?? [] as $assignment) {
                $sources[$assignment['set_key']][] = $assignment['type_key'];
            }
        }
        foreach ($sources as $setKey => $typeKeys) {
            $inventory['effective_category_type_sets'][] = ['type_key' => $typeKey, 'set_key' => $setKey,
                'inherited' => $typeKeys[0] !== $typeKey, 'assigned_at' => $typeKeys];
        }
    }
    $output = json_encode($inventory, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->query('COMMIT');
    echo $output . PHP_EOL;
    return 0;
} catch (Throwable $error) {
    if (isset($db) && $db->getOne('SELECT @@session.in_transaction')) {
        $db->query('ROLLBACK');
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    return 1;
}
