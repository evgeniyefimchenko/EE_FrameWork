<?php

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent discover reusable definitions without reading object values
use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\ContentBindingService;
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
    echo json_encode($inventory, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    return 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    return 1;
}
