<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent use one portable identity for API, inventory and model packages
final class ContentModelKeys {
    private const DEFINITIONS = [
        'property_types' => [Constants::PROPERTY_TYPES_TABLE, 'type_id', 'name'],
        'properties' => [Constants::PROPERTIES_TABLE, 'property_id', 'name', 'property_types'],
        'property_sets' => [Constants::PROPERTY_SETS_TABLE, 'set_id', 'name'],
        'category_types' => [Constants::CATEGORIES_TYPES_TABLE, 'type_id', 'name'],
        'owners' => [Constants::CATEGORIES_TABLE, 'category_id', 'title', 'category_types'],
    ];

    public static function option(string $language, string $section, int $id): string {
        return "content.model.$language.$section.$id";
    }

    public static function candidate(string $section, string $typeKey, string $name, array $reserved): string {
        $base = $section . '.' . substr(hash('sha256', $typeKey . "\0" . $name), 0, 24);
        $key = $base;
        // A renamed definition can still own the key originally derived from this name.
        for ($suffix = 2; isset($reserved[$key]); $suffix++) {
            $key = $base . '.' . $suffix;
        }
        return $key;
    }

    public static function forIds(string $language, string $section, array $ids, bool $pin = true): array {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $id) => $id > 0));
        if ($ids === []) {
            return [];
        }
        $language = strtoupper(trim($language));
        if (!in_array($language, ee_get_content_lang_codes(), true)) {
            throw new \InvalidArgumentException('Unknown content language.');
        }
        $db = SafeMySQL::gi();
        if ($section === 'roles') {
            return $db->getIndCol('role_id', 'SELECT role_id, role_key FROM ?n WHERE role_id IN (?a)', Constants::USERS_ROLES_TABLE, $ids);
        }
        $definition = self::DEFINITIONS[$section] ?? throw new \InvalidArgumentException('Unknown model key section.');
        [$table, $idField, $nameField] = $definition;
        if ($section === 'owners') {
            $ids = array_intersect($ids, array_merge(StorageCategoryService::rootIds(), array_column(ContentBindingService::listBindings($language), 'category_id')));
            if (!$ids) {
                return [];
            }
        }
        $typeColumn = isset($definition[3]) ? ', type_id' : '';
        $rows = $db->getAll("SELECT ?n, ?n $typeColumn FROM ?n WHERE language_code = ?s AND ?n IN (?a) ORDER BY ?n",
            $idField, $nameField, $table, $language, $idField, $ids, $idField);
        if (!$rows) {
            return [];
        }
        $options = [];
        foreach ($rows as $row) {
            $options[(int) $row[$idField]] = self::option($language, $section, (int) $row[$idField]);
        }
        $known = $db->getIndCol('option_key', 'SELECT option_key, option_value FROM ?n WHERE option_key IN (?a)', Constants::GLOBAL_OPTIONS, array_values($options));
        $reserved = [];
        if (count($known) < count($options)) {
            $reserved = array_fill_keys($db->getCol('SELECT option_value FROM ?n WHERE option_key LIKE ?s',
                Constants::GLOBAL_OPTIONS, "content.model.$language.$section.%"), true);
        }
        $typeIds = [];
        foreach ($rows as $row) {
            if (isset($definition[3]) && !isset($known[$options[$row[$idField]]])) {
                $typeIds[] = (int) $row['type_id'];
            }
        }
        $typeKeys = $typeIds ? self::forIds($language, $definition[3], $typeIds, $pin) : [];
        $result = $seen = [];
        foreach ($rows as $row) {
            $id = (int) $row[$idField];
            $option = $options[$id];
            $key = $known[$option] ?? self::candidate($section, $typeKeys[$row['type_id'] ?? 0] ?? '', (string) $row[$nameField], $reserved);
            if ($pin && !isset($known[$option])) {
                $db->query('INSERT INTO ?n (option_key, option_value) VALUES (?s, ?s) ON DUPLICATE KEY UPDATE option_key = VALUES(option_key)',
                    Constants::GLOBAL_OPTIONS, $option, $key);
                $key = (string) SysClass::getOption($option);
            }
            if (isset($seen[$key])) {
                throw new \DomainException("Duplicate model key: $section/$key.");
            }
            $result[$id] = $key;
            $seen[$key] = $reserved[$key] = true;
        }
        return $result;
    }

    public static function resolve(string $language, string $section, string $key): ?int {
        $db = SafeMySQL::gi();
        if ($section === 'roles') {
            return (int) $db->getOne('SELECT role_id FROM ?n WHERE role_key = ?s', Constants::USERS_ROLES_TABLE, $key) ?: null;
        }
        [$table, $column] = self::DEFINITIONS[$section] ?? throw new \InvalidArgumentException('Unknown model key section.');
        $ids = $db->getCol('SELECT ?n FROM ?n WHERE language_code = ?s', $column, $table, strtoupper(trim($language)));
        $map = self::forIds($language, $section, $ids, false);
        $id = array_search($key, $map, true);
        if ($id === false) {
            return null;
        }
        return (self::forIds($language, $section, [$id])[$id] ?? null) === $key ? (int) $id : null;
    }
}
