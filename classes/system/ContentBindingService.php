<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

/**
 * @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0
 * @ee-intent keep one editable site value and an explicit, language-specific reference to its field
 */
final class ContentBindingService {
    private const PREFIX = 'content.binding.';

    public static function read(string $key, ?string $languageCode = null): mixed {
        $language = self::language($languageCode);
        $optionKey = self::optionKey($key, $language);
        $encoded = SysClass::getOption($optionKey);
        if ($encoded === false) {
            throw new \DomainException("Unknown content binding: $key ($language).");
        }
        return self::resolveField(self::decodeReference($encoded), $language);
    }

    public static function bind(
        string $key,
        int $categoryId,
        int $setId,
        int $propertyId,
        string $fieldUid,
        ?string $languageCode = null,
        bool $replace = false
    ): array {
        $language = self::language($languageCode);
        $optionKey = self::optionKey($key, $language);
        if ($categoryId < 1 || $setId < 1 || $propertyId < 1 || trim($fieldUid) === '') {
            throw new \InvalidArgumentException('A positive category, set and property ID and an exact field UID are required.');
        }
        $reference = [
            'category_id' => $categoryId,
            'set_id' => $setId,
            'property_id' => $propertyId,
            'field_uid' => $fieldUid,
        ];
        self::resolveField($reference, $language);

        $encoded = json_encode($reference, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $update = $replace ? 'VALUES(option_value)' : 'option_value';
        SafeMySQL::gi()->query(
            "INSERT INTO ?n (option_key, option_value) VALUES (?s, ?s) ON DUPLICATE KEY UPDATE option_value = $update",
            Constants::GLOBAL_OPTIONS,
            $optionKey,
            $encoded
        );
        if (self::decodeReference(SysClass::getOption($optionKey)) !== $reference) {
            throw new \DomainException("Binding $key ($language) already points to another field. Use --replace to change its target.");
        }
        return ['key' => $key, 'language_code' => $language] + $reference;
    }

    public static function listBindings(?string $languageCode = null): array {
        $prefix = self::PREFIX . self::language($languageCode) . '.';
        $rows = SafeMySQL::gi()->getAll(
            'SELECT option_key, option_value FROM ?n WHERE option_key LIKE ?s ORDER BY option_key',
            Constants::GLOBAL_OPTIONS,
            $prefix . '%'
        );
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['key' => substr($row['option_key'], strlen($prefix))] + self::decodeReference($row['option_value']);
        }
        return $result;
    }

    private static function language(?string $languageCode): string {
        $language = strtoupper(trim($languageCode ?? ee_get_default_content_lang_code()));
        if (!in_array($language, ee_get_content_lang_codes(), true)) {
            throw new \InvalidArgumentException('Unknown content language. Available: ' . implode(', ', ee_get_content_lang_codes()));
        }
        return $language;
    }

    private static function optionKey(string $key, string $language): string {
        $optionKey = self::PREFIX . $language . '.' . $key;
        if (strlen($optionKey) > 255 || !preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/D', $key)) {
            throw new \InvalidArgumentException('Invalid content key. Use lowercase identifiers such as site.contacts.phone.');
        }
        return $optionKey;
    }

    private static function decodeReference(mixed $encoded): array {
        $reference = json_decode((string) $encoded, true, flags: JSON_THROW_ON_ERROR);
        foreach (['category_id', 'set_id', 'property_id'] as $name) {
            if (!is_int($reference[$name] ?? null) || $reference[$name] < 1) {
                throw new \UnexpectedValueException('Invalid stored reference: ' . $name);
            }
        }
        if (!is_string($reference['field_uid'] ?? null) || trim($reference['field_uid']) === '') {
            throw new \UnexpectedValueException('Invalid stored reference: field_uid');
        }
        return [
            'category_id' => $reference['category_id'],
            'set_id' => $reference['set_id'],
            'property_id' => $reference['property_id'],
            'field_uid' => $reference['field_uid'],
        ];
    }

    private static function resolveField(array $reference, string $language): mixed {
        $row = SafeMySQL::gi()->getRow(
            "SELECT c.type_id AS category_type_id, c.status AS category_status, c.search_enabled,
                    p.name, p.is_multiple, p.is_required, p.default_values, pt.fields, v.property_values
             FROM ?n c
             JOIN ?n s ON s.set_id = ?i AND s.language_code = c.language_code
             JOIN ?n link ON link.set_id = s.set_id AND link.property_id = ?i
             JOIN ?n p ON p.property_id = link.property_id AND p.language_code = c.language_code
             JOIN ?n pt ON pt.type_id = p.type_id
             LEFT JOIN ?n v ON v.entity_type = 'category' AND v.entity_id = c.category_id
               AND v.set_id = s.set_id AND v.property_id = p.property_id AND v.language_code = c.language_code
             WHERE c.category_id = ?i AND c.language_code = ?s AND p.entity_type IN ('category', 'all')",
            Constants::CATEGORIES_TABLE,
            Constants::PROPERTY_SETS_TABLE, $reference['set_id'],
            Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, $reference['property_id'],
            Constants::PROPERTIES_TABLE, Constants::PROPERTY_TYPES_TABLE, Constants::PROPERTY_VALUES_TABLE,
            $reference['category_id'], $language
        );
        if (!$row) {
            throw new \DomainException('Category or property assignment not found for language ' . $language . '.');
        }
        if ($row['category_status'] !== 'hidden' || (int) $row['search_enabled'] !== 0) {
            throw new \DomainException('The binding owner must be a category with status=hidden and search_enabled=0.');
        }
        $types = SysClass::getModelObject('admin', 'm_categories_types');
        if (!$types) {
            throw new \RuntimeException('Category type model is unavailable.');
        }
        if (!in_array($reference['set_id'], $types->getCategoriesTypeSetsData((int) $row['category_type_id']), true)) {
            throw new \DomainException('The selected set is outside the effective sets of the category type.');
        }
        $fields = PropertyFieldContract::buildRuntimeFields($row['default_values'], $row['property_values'], $row['fields'], $row);
        foreach ($fields as $field) {
            if ($field['uid'] === $reference['field_uid']) {
                return $field['value'];
            }
        }
        throw new \DomainException('Unknown field UID in the bound property: ' . $reference['field_uid']);
    }
}
