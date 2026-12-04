<?php

namespace classes\system;

// @ee-align 257 | @ee-flow 11>3>8
final class PropertyFieldContract {

    private const CHOICE_TYPES = ['select', 'checkbox', 'radio'];
    private const SUPPORTED_TYPES = [
        'text',
        'number',
        'date',
        'date-range',
        'time',
        'datetime-local',
        'hidden',
        'password',
        'file',
        'email',
        'phone',
        'select',
        'textarea',
        'image',
        'checkbox',
        'radio',
        'repeatable-group',
    ];

    public static function isChoiceType(string $type): bool {
        return in_array(strtolower(trim($type)), self::CHOICE_TYPES, true);
    }

    public static function isSupportedFieldType(string $type): bool {
        return in_array(strtolower(trim($type)), self::SUPPORTED_TYPES, true);
    }

    public static function decodeFieldList(mixed $payload): array {
        if (is_string($payload)) {
            $payload = trim($payload);
            if ($payload === '') {
                return [];
            }
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            } else {
                return [];
            }
        }

        if (!is_array($payload)) {
            return [];
        }

        if ($payload !== [] && !isset($payload['type']) && !isset($payload['default']) && !isset($payload['value']) && !isset($payload['uid'])) {
            foreach ($payload as &$item) {
                if (is_string($item) && trim($item) !== '') {
                    $item = ['type' => strtolower(trim($item))];
                }
            }
            unset($item);
        }

        if (isset($payload['type']) || isset($payload['default']) || isset($payload['value']) || isset($payload['uid'])) {
            return [$payload];
        }

        return array_values(array_filter($payload, static fn($item): bool => is_array($item)));
    }

    public static function normalizeTypeFields(mixed $fields): array {
        $decodedFields = self::decodeFieldList($fields);
        $normalized = [];
        $usedUids = [];
        foreach (array_values($decodedFields) as $index => $field) {
            $type = strtolower(trim((string) ($field['type'] ?? '')));
            if ($type === '' || !self::isSupportedFieldType($type)) {
                continue;
            }
            $uid = trim((string) ($field['uid'] ?? ''));
            if ($uid === '') {
                $uid = 'legacy_' . $index;
            }
            if (isset($usedUids[$uid])) {
                continue;
            }
            $usedUids[$uid] = true;
            $normalized[] = [
                'uid' => $uid,
                'type' => $type,
            ];
        }
        return $normalized;
    }

    public static function normalizeDefaultFieldsForStorage(
        mixed $payload,
        mixed $typeFields = [],
        array $propertyMeta = [],
        mixed $existingDefaults = []
    ): array {
        $typeItems = self::decodeFieldList($typeFields);
        $typeDefinitions = self::normalizeTypeFields($typeItems);
        $submittedItems = self::decodeFieldList($payload);
        $existingItems = self::decodeFieldList($existingDefaults);

        if (empty($typeDefinitions)) {
            foreach ($submittedItems as $index => $submittedItem) {
                $type = strtolower(trim((string) ($submittedItem['type'] ?? '')));
                if ($type === '') {
                    continue;
                }
                $typeDefinitions[] = [
                    'uid' => trim((string) ($submittedItem['uid'] ?? ('legacy_' . $index))),
                    'type' => $type,
                ];
            }
        }

        $submittedByUid = self::indexByUid($submittedItems, false);
        $existingByUid = self::indexByUid($existingItems, false);
        $existingByTypeUid = array_column(array_filter($existingItems, static fn(array $item) => isset($item['type_uid'])), null, 'type_uid');
        $explicitTypeUids = self::indexByUid($typeItems, false);
        $typeUids = array_column($typeDefinitions, null, 'uid');
        $normalized = [];

        foreach (array_values($typeDefinitions) as $index => $fieldDefinition) {
            $uid = trim((string) ($fieldDefinition['uid'] ?? ''));
            if ($uid === '') {
                $uid = 'legacy_' . $index;
            }
            $existingItem = $existingByUid[$uid] ?? $existingByTypeUid[$uid] ?? self::valueFieldAt($existingByUid, $existingItems, $uid, $index);
            // Old field types described positions only. The property definition owns their UIDs.
            $legacySlot = $typeItems !== [] && (!isset($explicitTypeUids[$uid]) || preg_match('/^legacy_\d+$/D', $uid));
            if ($existingItem === null && $legacySlot) {
                $candidate = $existingItems[$index] ?? [];
                if (($candidate['type_uid'] ?? $uid) === $uid && ($candidate['type'] ?? '') === $fieldDefinition['type'] && !isset($typeUids[$candidate['uid'] ?? ''])) {
                    $existingItem = $candidate;
                }
            }
            $propertyUid = ($existingItem['uid'] ?? '') !== '' ? $existingItem['uid'] : $uid;
            $submittedItem = self::valueFieldAt($submittedByUid, $submittedItems, $propertyUid, $index);
            if ($submittedItem === null && $legacySlot && $existingItem === null) {
                $candidate = $submittedItems[$index] ?? [];
                $candidateUid = $candidate['uid'] ?? '';
                if (($candidate['type'] ?? '') === $fieldDefinition['type'] && !isset($typeUids[$candidateUid]) && !isset($existingByUid[$candidateUid])) {
                    $submittedItem = $candidate;
                }
            }
            $existingItem ??= [];
            $submittedItem ??= $existingItem;
            $definition = self::normalizeDefaultFieldItem($submittedItem, [
                'uid' => $propertyUid,
                'type' => strtolower(trim((string) ($fieldDefinition['type'] ?? 'text'))) ?: 'text',
            ], $propertyMeta, $existingItem, $index);
            if ($typeItems !== [] && $definition['uid'] !== $uid) {
                $definition['type_uid'] = $uid;
            }
            $normalized[] = $definition;
        }

        return array_values($normalized);
    }

    public static function normalizeValueFieldsForStorage(
        mixed $payload,
        mixed $defaultFields = [],
        mixed $typeFields = [],
        array $propertyMeta = [],
        mixed $storedFields = []
    ): array {
        $normalizedDefaults = self::normalizeDefaultFieldsForStorage($defaultFields, $typeFields, $propertyMeta, $defaultFields);
        $submittedItems = self::decodeFieldList($payload);
        $submittedByUid = self::indexByUid($submittedItems, false);
        $storedItems = self::decodeFieldList($storedFields);
        $storedByUid = self::indexByUid($storedItems, false);
        $normalized = [];

        foreach (array_values($normalizedDefaults) as $index => $defaultField) {
            $uid = (string) ($defaultField['uid'] ?? ('legacy_' . $index));
            $submittedItem = self::valueFieldAt($submittedByUid, $submittedItems, $uid, $index);
            $storedItem = self::valueFieldAt($storedByUid, $storedItems, $uid, $index) ?? [];
            if ($submittedItem === null && ($storedItem['type'] ?? '') === $defaultField['type'] && array_key_exists('value', $storedItem)) {
                $normalized[] = ['uid' => $uid, 'type' => $defaultField['type'], 'value' => $storedItem['value']];
            } else {
                $normalized[] = self::compactValueField($submittedItem ?? $storedItem, $defaultField);
            }
        }

        return array_values($normalized);
    }

    public static function buildRuntimeFields(
        mixed $defaultFields = [],
        mixed $storedFields = [],
        mixed $typeFields = [],
        array $propertyMeta = []
    ): array {
        $normalizedDefaults = self::normalizeDefaultFieldsForStorage($defaultFields, $typeFields, $propertyMeta, $defaultFields);
        $storedItems = self::decodeFieldList($storedFields);
        $storedByUid = self::indexByUid($storedItems, false);
        $runtime = [];

        foreach (array_values($normalizedDefaults) as $index => $defaultField) {
            $uid = (string) ($defaultField['uid'] ?? ('legacy_' . $index));
            $storedItem = self::valueFieldAt($storedByUid, $storedItems, $uid, $index) ?? [];
            $runtime[] = self::hydrateRuntimeField($defaultField, $storedItem);
        }

        return array_values($runtime);
    }

    // Historical rows without UIDs follow the source schema, even after a reorder.
    public static function identifyStoredFields(mixed $payload, array $sourceFields): array {
        $items = self::decodeFieldList($payload);
        foreach ($items as $index => &$item) {
            if (trim((string) ($item['uid'] ?? '')) === '' && isset($sourceFields[$index]['uid'])) {
                $item['uid'] = $sourceFields[$index]['uid'];
            }
        }
        unset($item);
        return $items;
    }

    // JSON object keys may be reordered by the database. Array positions and scalar types are significant.
    public static function sameStoredValue(mixed $left, mixed $right): bool {
        if ($left === $right) {
            return true;
        }
        if (!is_array($left) || !is_array($right) || count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right) || !self::sameStoredValue($value, $right[$key])) {
                return false;
            }
        }
        return true;
    }

    public static function rebuildStoredValues(mixed $payload, array $beforeDefaults, array $afterDefaults): array {
        $stored = self::indexByUid(self::identifyStoredFields($payload, $beforeDefaults), false);
        $before = self::indexByUid($beforeDefaults, false);
        // A row matching the old default follows the new default. Extra UIDs can belong to a newer edit.
        $inherited = array_diff_key($stored, $before) === [];
        foreach ($stored as $uid => $item) {
            if (!$inherited) {
                break;
            }
            $previous = self::compactValueField([], $before[$uid]);
            $inherited = self::sameStoredValue($item['value'] ?? $item['default'] ?? $previous['value'], $previous['value']);
        }

        $result = [];
        foreach ($afterDefaults as $field) {
            $uid = $field['uid'];
            $item = $stored[$uid] ?? [];
            $oldField = $before[$uid] ?? null;
            if ($inherited || !$item) {
                $result[] = self::compactValueField([], $field);
            } elseif (($item['type'] ?? '') === $field['type'] && array_key_exists('value', $item)
                && ($oldField === null || (
                    $oldField['type'] === $field['type']
                    && $oldField['multiple'] === $field['multiple']
                    && $oldField['field_multiple'] === $field['field_multiple']
                    && $oldField['repeatable_property'] === $field['repeatable_property']
                    && self::sameStoredValue($oldField['fields'] ?? [], $field['fields'] ?? [])
                    && self::sameStoredValue($oldField['options'] ?? [], $field['options'] ?? [])
                ))) {
                $result[] = ['uid' => $uid, 'type' => $field['type'], 'value' => $item['value']];
            } else {
                if ($oldField !== null && $oldField['type'] === $field['type']
                    && $oldField['repeatable_property'] !== $field['repeatable_property']
                    && array_key_exists('value', $item)
                    && ($field['type'] === 'repeatable-group' || $field['field_multiple'])) {
                    $value = $item['value'];
                    $item['value'] = $field['repeatable_property']
                        ? ($value === [] || $value === '' ? [] : [$value])
                        : (is_array($value) ? ($value[0] ?? []) : $value);
                }
                $result[] = self::compactValueField($item, $field);
            }
        }
        return $result;
    }

    // Only UID-less rows from older installations can identify a value by its position.
    private static function valueFieldAt(array $byUid, array $items, string $uid, int $index): ?array {
        if (isset($byUid[$uid])) {
            return $byUid[$uid];
        }
        $item = $items[$index] ?? null;
        return is_array($item) && ($item['uid'] ?? '') === '' ? $item : null;
    }

    public static function validateApiFields(array $fields, array $schema, bool $creating, array $context): OperationResult {
        if (!array_is_list($fields)) {
            return OperationResult::validation('fields must be a list.', $context);
        }
        $definitions = array_column($schema, null, 'uid');
        $seen = [];
        foreach ($fields as $index => $field) {
            $uid = is_array($field) ? ($field['uid'] ?? null) : null;
            $fieldContext = $context + ['field_index' => $index, 'uid' => is_string($uid) ? $uid : null];
            if (!is_string($uid) || !isset($definitions[$uid])) {
                return OperationResult::validation('An explicit field UID from the schema is required.', $fieldContext);
            }
            if (isset($seen[$uid])) {
                return OperationResult::validation('Duplicate field UID.', $fieldContext);
            }
            $seen[$uid] = true;
            $definition = $definitions[$uid];
            if (array_key_exists('type', $field) && $field['type'] !== $definition['type']) {
                return OperationResult::validation('Field type does not match the schema.', $fieldContext);
            }
            if (!array_key_exists('value', $field) || !self::validApiValue($field['value'], $definition)) {
                return OperationResult::validation('Invalid field value.', $fieldContext + ['expected_type' => $definition['type']]);
            }
        }
        if ($creating) {
            foreach ($schema as $definition) {
                if (!isset($seen[$definition['uid']]) && !empty($definition['required'])
                    && !self::valueHasMeaningfulContent($definition['value'] ?? null)) {
                    return OperationResult::validation('Required field has no value or default.', $context + ['uid' => $definition['uid']]);
                }
            }
        }
        return OperationResult::success();
    }

    private static function validApiValue(mixed $value, array $field): bool {
        if (!empty($field['required']) && !self::valueHasMeaningfulContent($value)) {
            return false;
        }
        $type = $field['type'];
        if (self::isChoiceType($type)) {
            $tokens = is_array($value) ? $value : [$value];
            $keys = array_column($field['options'], 'key');
            $validToken = static fn($token) => is_string($token) && ($token === '' || in_array($token, $keys, true));
            if (!empty($field['repeatable_property']) && !empty($field['field_multiple'])) {
                return array_is_list($tokens) && array_all($tokens, static fn($slot) => is_array($slot)
                    ? array_is_list($slot) && array_all($slot, $validToken)
                    : $validToken($slot));
            }
            return array_is_list($tokens) && (!empty($field['multiple']) || count($tokens) <= 1) && array_all($tokens, $validToken);
        }
        if ($type === 'repeatable-group') {
            $groups = empty($field['repeatable_property']) ? [$value] : $value;
            if (!is_array($groups) || !array_is_list($groups)) {
                return false;
            }
            $children = array_column($field['fields'], null, 'uid');
            foreach ($groups as $rows) {
                if (!is_array($rows) || !array_is_list($rows)) {
                    return false;
                }
                foreach ($rows as $row) {
                    $values = is_array($row) ? ($row['values'] ?? null) : null;
                    if (!is_array($values) || array_diff_key($values, $children)) {
                        return false;
                    }
                    foreach ($children as $uid => $child) {
                        if (array_key_exists($uid, $values) ? !self::validApiValue($values[$uid], $child) : !empty($child['required'])) {
                            return false;
                        }
                    }
                }
            }
            return true;
        }
        if (empty($field['multiple'])) {
            return self::validApiItem($value, $type);
        }
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if ($type !== 'date-range' && is_array($item) && !empty($field['repeatable_property']) && !empty($field['field_multiple'])) {
                if (!array_is_list($item) || !array_all($item, static fn($part) => self::validApiItem($part, $type))) {
                    return false;
                }
            } elseif (!self::validApiItem($item, $type)) {
                return false;
            }
        }
        return true;
    }

    private static function validApiItem(mixed $value, string $type): bool {
        if ($type === 'date-range') {
            return is_array($value) && $value !== [] && !array_diff_key($value, ['from' => true, 'to' => true])
                && array_all($value, static fn($bound) => is_string($bound));
        }
        if ($type === 'number') {
            return $value === '' || (is_numeric($value) && is_finite((float) $value));
        }
        if (in_array($type, ['file', 'image'], true) && is_int($value)) {
            return $value > 0;
        }
        if (!is_string($value)) {
            return false;
        }
        if ($value === '') {
            return true;
        }
        return match ($type) {
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) === 1
                && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]),
            'time' => preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,3})?)?$/D', $value) === 1,
            'datetime-local' => preg_match('/^(\S+)[T ](\S+)$/D', $value, $parts) === 1
                && self::validApiItem($parts[1], 'date') && self::validApiItem($parts[2], 'time'),
            default => true,
        };
    }

    private static function normalizeDefaultFieldItem(
        array $sourceItem,
        array $fieldDefinition,
        array $propertyMeta,
        array $existingItem,
        int $index
    ): array {
        $type = strtolower(trim((string) ($fieldDefinition['type'] ?? 'text'))) ?: 'text';
        $uid = trim((string) ($sourceItem['uid'] ?? ''));
        if ($uid === '') {
            $uid = trim((string) ($fieldDefinition['uid'] ?? $existingItem['uid'] ?? ''));
        }
        if ($uid === '') {
            $uid = 'legacy_' . $index;
        }

        $propertyName = self::normalizeDisplayText($propertyMeta['name'] ?? '');
        $required = self::toFlag($sourceItem['required'] ?? $existingItem['required'] ?? ($propertyMeta['is_required'] ?? 0));
        $repeatableProperty = self::toFlag($propertyMeta['is_multiple'] ?? 0);
        $fieldMultiple = self::resolveMultipleFlag($type, $sourceItem['field_multiple'] ?? $sourceItem['multiple'] ?? $existingItem['field_multiple'] ?? $existingItem['multiple'] ?? 0);
        $multiple = $repeatableProperty ? 1 : $fieldMultiple;
        $labelFallback = self::normalizeDisplayText($sourceItem['label'] ?? $existingItem['label'] ?? $propertyName);
        $titleFallback = self::normalizeDisplayText($sourceItem['title'] ?? $existingItem['title'] ?? '');

        $normalized = [
            'uid' => $uid,
            'type' => $type,
            'label' => $labelFallback,
            'title' => $titleFallback,
            'required' => $required,
            'multiple' => $multiple,
            'field_multiple' => $fieldMultiple,
            'repeatable_property' => $repeatableProperty,
            'is_title' => self::toFlag($sourceItem['is_title'] ?? $existingItem['is_title'] ?? 0),
        ];

        if ($type === 'repeatable-group') {
            $normalized['multiple'] = 1;
            $normalized['field_multiple'] = 1;
            $normalized['fields'] = self::normalizeRepeatableGroupFields(
                $sourceItem['fields'] ?? [],
                is_array($existingItem['fields'] ?? null) ? $existingItem['fields'] : []
            );
            $sourceDefault = array_key_exists('default', $sourceItem)
                ? $sourceItem['default']
                : ($sourceItem['value'] ?? ($existingItem['default'] ?? []));
            $normalized['default'] = self::normalizeRepeatableGroupRows($sourceDefault, $normalized['fields']);
            return $normalized;
        }

        if (self::isChoiceType($type)) {
            [$options, $selectedKeys] = self::normalizeChoiceDefinition($type, $sourceItem, $existingItem, $multiple);
            $normalized['options'] = $options;
            $normalized['default'] = $selectedKeys;
            return $normalized;
        }

        $sourceDefault = array_key_exists('default', $sourceItem)
            ? $sourceItem['default']
            : ($sourceItem['value'] ?? ($existingItem['default'] ?? ''));
        if ($type === 'date-range') {
            $normalized['default'] = self::normalizeDateRangeValue($sourceDefault, (bool) $fieldMultiple);
            return $normalized;
        }
        $storedScalar = ($existingItem['field_multiple'] ?? null) === $fieldMultiple
            && ($existingItem['repeatable_property'] ?? null) === $repeatableProperty
            && ($existingItem['type'] ?? null) === $type && ($existingItem['default'] ?? null) === $sourceDefault;
        $normalized['default'] = $storedScalar ? $sourceDefault : self::normalizeScalarOrList($sourceDefault, (bool) $multiple);
        return $normalized;
    }

    private static function hydrateRuntimeField(array $defaultField, array $storedItem): array {
        $defaultField['value'] = self::compactValueField($storedItem, $defaultField)['value'];
        return $defaultField;
    }

    /** Read a single schema field with the same fallback and normalization used by a card GET. */
    public static function readScalarFieldValue(array $field, int $position, mixed $storedFields): ?string {
        $items = self::decodeFieldList($storedFields);
        $stored = self::valueFieldAt(self::indexByUid($items, false), $items, $field['uid'], $position);
        $value = self::compactValueField($stored ?? [], $field)['value'];
        return is_scalar($value) ? (string) $value : null;
    }

    private static function compactValueField(array $submittedItem, array $defaultField): array {
        $type = strtolower(trim((string) ($defaultField['type'] ?? 'text'))) ?: 'text';
        $uid = trim((string) ($defaultField['uid'] ?? $submittedItem['uid'] ?? ''));
        $repeatableProperty = !empty($defaultField['repeatable_property']);

        $normalized = [
            'uid' => $uid,
            'type' => $type,
        ];

        if (self::isChoiceType($type)) {
            $sourceValue = array_key_exists('value', $submittedItem)
                ? $submittedItem['value']
                : ($submittedItem['default'] ?? ($defaultField['default'] ?? []));
            if ($repeatableProperty) {
                if (!array_key_exists('value', $submittedItem) && !empty($defaultField['field_multiple']) && $sourceValue !== []) {
                    $sourceValue = [$sourceValue];
                }
                $normalized['value'] = self::normalizeRepeatableChoiceValues($sourceValue, $defaultField);
                return $normalized;
            }
            $normalized['value'] = self::normalizeChoiceValue(
                $sourceValue,
                $defaultField,
                !empty($defaultField['multiple'])
            );
            return $normalized;
        }

        $sourceValue = array_key_exists('value', $submittedItem)
            ? $submittedItem['value']
            : ($submittedItem['default'] ?? ($defaultField['default'] ?? ''));
        if ($type === 'repeatable-group') {
            if ($repeatableProperty && !array_key_exists('value', $submittedItem) && $sourceValue !== []) {
                $sourceValue = [$sourceValue];
            }
            $normalized['value'] = self::normalizeRepeatableGroupValue($sourceValue, $defaultField, $repeatableProperty);
            return $normalized;
        }
        if ($type === 'date-range') {
            $normalized['value'] = self::normalizeDateRangeValue($sourceValue, !empty($defaultField['multiple']), $repeatableProperty);
            return $normalized;
        }
        if (in_array($type, ['file', 'image'], true)) {
            $normalized['value'] = self::normalizeFileReferenceValue($sourceValue, !empty($defaultField['multiple']), $repeatableProperty);
            return $normalized;
        }

        $normalized['value'] = !array_key_exists('value', $submittedItem) && $sourceValue === $defaultField['default']
            ? $sourceValue
            : self::normalizeScalarOrList($sourceValue, !empty($defaultField['multiple']), $repeatableProperty);
        return $normalized;
    }

    private static function normalizeChoiceDefinition(string $type, array $sourceItem, array $existingItem, int $multiple): array {
        $existingOptions = is_array($existingItem['options'] ?? null) ? array_values($existingItem['options']) : [];

        if (is_array($sourceItem['options'] ?? null)) {
            return self::normalizeChoiceOptionsArray(
                $sourceItem['options'],
                $sourceItem['default'] ?? ($sourceItem['value'] ?? null),
                $existingOptions,
                $type,
                $multiple
            );
        }

        if ($type === 'select') {
            $legacySelect = self::parseLegacySelectPayload($sourceItem['default'] ?? ($sourceItem['value'] ?? null), $existingOptions, $multiple);
            if ($legacySelect !== null) {
                return [$legacySelect['options'], $legacySelect['selected']];
            }
        }

        return self::normalizeIndexedChoiceDefinition($type, $sourceItem, $existingOptions, $multiple);
    }

    private static function normalizeChoiceOptionsArray(
        array $options,
        mixed $selectedSource,
        array $existingOptions,
        string $type,
        int $multiple
    ): array {
        $normalizedOptions = [];
        $selectedKeys = [];
        $usedKeys = [];
        $explicitSelection = $selectedSource !== null ? self::normalizeChoiceTokens($selectedSource) : null;

        foreach (array_values($options) as $index => $option) {
            if (!is_array($option)) {
                continue;
            }
            $label = trim((string) ($option['label'] ?? ''));
            if ($label === '') {
                continue;
            }

            $existingKey = self::findExistingOptionKey($existingOptions, $label, $index);
            $candidateKey = trim((string) ($option['key'] ?? ($option['value'] ?? $existingKey)));
            $key = self::normalizeOptionKey($candidateKey !== '' ? $candidateKey : $label, $index, $usedKeys);
            $usedKeys[$key] = true;

            $normalizedOptions[] = [
                'key' => $key,
                'label' => $label,
                'sort' => isset($option['sort']) ? (int) $option['sort'] : (($index + 1) * 10),
                'disabled' => self::toFlag($option['disabled'] ?? 0),
            ];

            $isSelected = $explicitSelection !== null
                ? in_array($key, $explicitSelection, true)
                : self::toFlag($option['selected'] ?? ($option['checked'] ?? 0)) === 1;
            if ($isSelected) {
                $selectedKeys[] = $key;
            }
        }

        return [$normalizedOptions, self::finalizeChoiceSelection($selectedKeys, $normalizedOptions, $type, $multiple)];
    }

    private static function normalizeIndexedChoiceDefinition(
        string $type,
        array $sourceItem,
        array $existingOptions,
        int $multiple
    ): array {
        $labelSource = $sourceItem['option_label'] ?? ($sourceItem['label'] ?? []);
        $keySource = $sourceItem['option_key'] ?? [];

        $labels = [];
        if (is_array($labelSource)) {
            foreach ($labelSource as $label) {
                $label = trim((string) $label);
                if ($label !== '') {
                    $labels[] = $label;
                }
            }
        } elseif (is_array($existingOptions)) {
            foreach ($existingOptions as $option) {
                $label = trim((string) ($option['label'] ?? ''));
                if ($label !== '') {
                    $labels[] = $label;
                }
            }
        }

        $selectedIndexes = self::normalizeIndexedSelectionTokens(
            $sourceItem['option_selected'] ?? ($sourceItem['default'] ?? ($sourceItem['value'] ?? []))
        );

        $normalizedOptions = [];
        $selectedKeys = [];
        $usedKeys = [];

        foreach ($labels as $index => $label) {
            $existingKey = self::findExistingOptionKey($existingOptions, $label, $index);
            $candidateKey = is_array($keySource) ? trim((string) ($keySource[$index] ?? $existingKey)) : $existingKey;
            $key = self::normalizeOptionKey($candidateKey !== '' ? $candidateKey : $label, $index, $usedKeys);
            $usedKeys[$key] = true;

            $normalizedOptions[] = [
                'key' => $key,
                'label' => $label,
                'sort' => ($index + 1) * 10,
                'disabled' => 0,
            ];

            if (isset($selectedIndexes[$index])) {
                $selectedKeys[] = $key;
            }
        }

        return [$normalizedOptions, self::finalizeChoiceSelection($selectedKeys, $normalizedOptions, $type, $multiple)];
    }

    private static function parseLegacySelectPayload(mixed $payload, array $existingOptions, int $multiple): ?array {
        if (!is_string($payload)) {
            return null;
        }
        $payload = html_entity_decode(trim($payload));
        if ($payload === '' || (!str_contains($payload, '{|}') && !str_contains($payload, '='))) {
            return null;
        }

        $options = [];
        $selected = [];
        $usedKeys = [];
        foreach (explode('{|}', $payload) as $index => $rawOption) {
            $rawOption = trim((string) $rawOption);
            if ($rawOption === '') {
                continue;
            }
            [$rawLabel, $rawValue] = array_pad(explode('=', $rawOption, 2), 2, '');
            $isSelected = str_contains($rawValue, '{*}');
            $rawValue = str_replace('{*}', '', $rawValue);
            $label = trim((string) $rawLabel);
            if ($label === '') {
                continue;
            }
            $existingKey = self::findExistingOptionKey($existingOptions, $label, $index);
            $candidateKey = trim($rawValue) !== '' ? trim($rawValue) : $existingKey;
            $key = self::normalizeOptionKey($candidateKey !== '' ? $candidateKey : $label, $index, $usedKeys);
            $usedKeys[$key] = true;
            $options[] = [
                'key' => $key,
                'label' => $label,
                'sort' => ($index + 1) * 10,
                'disabled' => 0,
            ];
            if ($isSelected) {
                $selected[] = $key;
            }
        }

        return [
            'options' => $options,
            'selected' => self::finalizeChoiceSelection($selected, $options, 'select', $multiple),
        ];
    }

    private static function normalizeChoiceValue(mixed $sourceValue, array $defaultField, bool $multiple): array {
        $type = strtolower(trim((string) ($defaultField['type'] ?? 'select'))) ?: 'select';
        $allowedKeys = [];
        foreach ((array) ($defaultField['options'] ?? []) as $option) {
            if (!is_array($option)) {
                continue;
            }
            $key = trim((string) (($option['key'] ?? '') !== '' ? ($option['key'] ?? '') : ($option['value'] ?? '')));
            if ($key !== '') {
                $allowedKeys[$key] = true;
            }
        }

        $selectedKeys = self::normalizeChoiceTokens($sourceValue);

        $selectedKeys = self::normalizeLegacyChoiceTokens($selectedKeys, (array) ($defaultField['options'] ?? []));
        $selectedKeys = array_values(array_filter($selectedKeys, static fn(string $key): bool => isset($allowedKeys[$key])));
        return self::finalizeChoiceSelection($selectedKeys, (array) ($defaultField['options'] ?? []), $type, (int) $multiple);
    }

    private static function normalizeLegacyChoiceTokens(array $selectedKeys, array $options): array {
        $normalized = [];
        $allowedKeys = [];
        $orderedOptions = [];

        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            $key = trim((string) (($option['key'] ?? '') !== '' ? ($option['key'] ?? '') : ($option['value'] ?? '')));
            if ($key === '') {
                continue;
            }
            $allowedKeys[$key] = true;
            $option['key'] = $key;
            $orderedOptions[] = $option;
        }

        foreach ($selectedKeys as $selectedKey) {
            $selectedKey = trim((string) $selectedKey);
            if ($selectedKey === '') {
                continue;
            }
            if (isset($allowedKeys[$selectedKey])) {
                $normalized[] = $selectedKey;
                continue;
            }
            if (ctype_digit($selectedKey)) {
                $numericIndex = (int) $selectedKey;
                $optionKeyVariant = 'option_' . $selectedKey;
                if (isset($allowedKeys[$optionKeyVariant])) {
                    $normalized[] = $optionKeyVariant;
                    continue;
                }
                if ($numericIndex > 0 && isset($orderedOptions[$numericIndex - 1]['key'])) {
                    $normalized[] = (string) $orderedOptions[$numericIndex - 1]['key'];
                    continue;
                }
            }
            if (preg_match('/^option_(\d+)$/', $selectedKey, $matches) === 1) {
                $fallbackNumericKey = (string) ((int) $matches[1]);
                if (isset($allowedKeys[$fallbackNumericKey])) {
                    $normalized[] = $fallbackNumericKey;
                }
            }
        }

        return array_values(array_unique($normalized));
    }

    private static function normalizeRepeatableChoiceValues(mixed $sourceValue, array $defaultField): array {
        if ($sourceValue === null || $sourceValue === '') {
            return [];
        }
        $normalized = [];
        $multiple = !empty($defaultField['field_multiple']);
        foreach (is_array($sourceValue) ? $sourceValue : (array) $sourceValue as $item) {
            $tokens = self::normalizeChoiceValue($item, $defaultField, $multiple);
            $normalized[] = $multiple ? $tokens : ($tokens[0] ?? '');
        }

        return array_values($normalized);
    }

    private static function normalizeScalarOrList(mixed $value, bool $multiple, bool $preservePositions = false): string|array {
        if ($multiple) {
            if ($value === null || $value === '') {
                return [];
            }
            if (!is_array($value)) {
                return [self::normalizeScalar($value)];
            }
            if (self::containsNestedArray($value)) {
                $normalizedTree = self::normalizeNestedScalarTree($value, $preservePositions);
                return is_array($normalizedTree) ? $normalizedTree : [];
            }
            $normalized = [];
            foreach ($value as $item) {
                $item = self::normalizeScalar($item);
                if ($preservePositions || $item !== '') {
                    $normalized[] = $item;
                }
            }
            return array_values($normalized);
        }

        if (is_array($value)) {
            $value = reset($value);
        }
        return self::normalizeScalar($value);
    }

    private static function normalizeRepeatableGroupFields(mixed $fields, array $existingFields = []): array {
        $decodedFields = self::decodeFieldList($fields);
        if ($decodedFields === [] && $existingFields !== []) {
            $decodedFields = self::decodeFieldList($existingFields);
        }

        if ($decodedFields === []) {
            $decodedFields = [[
                'uid' => 'group_field_0',
                'type' => 'text',
                'label' => 'Value',
                'default' => '',
            ]];
        }

        $existingByUid = self::indexByUid(self::decodeFieldList($existingFields));
        $normalized = [];
        $usedUids = [];
        foreach (array_values($decodedFields) as $index => $field) {
            if (!is_array($field)) {
                continue;
            }
            $type = strtolower(trim((string) ($field['type'] ?? 'text'))) ?: 'text';
            if (in_array($type, ['repeatable-group', 'file', 'image'], true) || !self::isSupportedFieldType($type)) {
                continue;
            }
            $uid = trim((string) ($field['uid'] ?? ''));
            if ($uid === '') {
                $uid = 'group_field_' . $index;
            }
            $uid = self::normalizeGroupFieldUid($uid, $index, $usedUids);
            $usedUids[$uid] = true;

            $existing = $existingByUid[$uid] ?? [];
            $normalized[] = self::normalizeDefaultFieldItem(
                array_merge($field, ['uid' => $uid, 'type' => $type]),
                ['uid' => $uid, 'type' => $type],
                [
                    'name' => $field['label'] ?? $field['title'] ?? '',
                    'is_multiple' => 0,
                    'is_required' => 0,
                ],
                $existing,
                $index
            );
        }

        return array_values($normalized);
    }

    private static function normalizeRepeatableGroupValue(mixed $value, array $defaultField, bool $parentRepeatable): array {
        $fields = is_array($defaultField['fields'] ?? null) ? $defaultField['fields'] : [];
        if ($fields === []) {
            return [];
        }

        if ($parentRepeatable) {
            if ($value === null || $value === '') {
                return [];
            }
            if (!is_array($value)) {
                return [];
            }
            $normalized = [];
            foreach ($value as $itemRows) {
                $normalized[] = self::normalizeRepeatableGroupRows($itemRows, $fields);
            }
            return array_values($normalized);
        }

        return self::normalizeRepeatableGroupRows($value, $fields);
    }

    private static function normalizeRepeatableGroupRows(mixed $rows, array $fields): array {
        if ($rows === null || $rows === '' || $fields === []) {
            return [];
        }
        if (!is_array($rows)) {
            return [];
        }

        if (self::isRepeatableGroupRow($rows, $fields)) {
            $rows = [$rows];
        }

        $normalizedRows = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sourceValues = is_array($row['values'] ?? null) ? $row['values'] : $row;
            $values = [];
            $hasValue = false;
            foreach (array_values($fields) as $childIndex => $childField) {
                if (!is_array($childField)) {
                    continue;
                }
                $childUid = (string) ($childField['uid'] ?? ('group_field_' . $childIndex));
                $childType = (string) ($childField['type'] ?? 'text');
                $childSource = $sourceValues[$childUid] ?? ($sourceValues[$childIndex] ?? null);
                $compact = self::compactValueField([
                    'uid' => $childUid,
                    'type' => $childType,
                    'value' => $childSource,
                ], $childField);
                $values[$childUid] = $compact['value'] ?? null;
                if (self::valueHasMeaningfulContent($values[$childUid])) {
                    $hasValue = true;
                }
            }

            if ($hasValue) {
                $normalizedRows[] = ['values' => $values];
            }
        }

        return array_values($normalizedRows);
    }

    private static function isRepeatableGroupRow(array $value, array $fields): bool {
        if (is_array($value['values'] ?? null)) {
            return true;
        }
        $hasNamedFieldKey = false;
        foreach ($fields as $index => $field) {
            if (!is_array($field)) {
                continue;
            }
            $uid = (string) ($field['uid'] ?? ('group_field_' . $index));
            if (array_key_exists($uid, $value)) {
                $hasNamedFieldKey = true;
                break;
            }
        }
        if ($hasNamedFieldKey) {
            return true;
        }

        if (!array_is_list($value) || count($value) > count($fields)) {
            return false;
        }

        foreach ($value as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (is_array($item['values'] ?? null)) {
                return false;
            }
            foreach ($fields as $index => $field) {
                if (!is_array($field)) {
                    continue;
                }
                $uid = (string) ($field['uid'] ?? ('group_field_' . $index));
                if (array_key_exists($uid, $item)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function normalizeGroupFieldUid(string $uid, int $index, array $usedUids): string {
        $uid = self::slugifyKey($uid);
        if ($uid === '') {
            $uid = 'group-field-' . ($index + 1);
        }
        $base = $uid;
        $suffix = 2;
        while (isset($usedUids[$uid])) {
            $uid = $base . '-' . $suffix;
            $suffix++;
        }
        return $uid;
    }

    private static function valueHasMeaningfulContent(mixed $value): bool {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::valueHasMeaningfulContent($item)) {
                    return true;
                }
            }
            return false;
        }
        if (is_object($value) || $value === null) {
            return false;
        }
        return trim((string) $value) !== '';
    }

    private static function normalizeDateRangeValue(mixed $value, bool $multiple, bool $preservePositions = false): array {
        if ($multiple) {
            if ($value === null || $value === '') {
                return [];
            }
            if (!is_array($value)) {
                $range = self::normalizeDateRangeItem($value);
                return self::dateRangeHasValue($range) || $preservePositions ? [$range] : [];
            }
            if (self::isDateRangeAssoc($value)) {
                $range = self::normalizeDateRangeItem($value);
                return self::dateRangeHasValue($range) || $preservePositions ? [$range] : [];
            }

            $normalized = [];
            foreach ($value as $item) {
                $range = self::normalizeDateRangeItem($item);
                if ($preservePositions || self::dateRangeHasValue($range)) {
                    $normalized[] = $range;
                }
            }
            return array_values($normalized);
        }

        if (is_array($value) && !self::isDateRangeAssoc($value) && self::containsNestedArray($value)) {
            foreach ($value as $item) {
                $range = self::normalizeDateRangeItem($item);
                if (self::dateRangeHasValue($range)) {
                    return $range;
                }
            }
            return ['from' => '', 'to' => ''];
        }

        return self::normalizeDateRangeItem($value);
    }

    private static function normalizeDateRangeItem(mixed $value): array {
        if (is_array($value)) {
            $from = $value['from'] ?? $value['date_from'] ?? $value['start'] ?? $value[0] ?? '';
            $to = $value['to'] ?? $value['date_to'] ?? $value['end'] ?? $value[1] ?? '';
            return [
                'from' => self::normalizeScalar($from),
                'to' => self::normalizeScalar($to),
            ];
        }

        $scalar = self::normalizeScalar($value);
        if ($scalar !== '' && preg_match('/^(.+?)\s*(?:-|–|—|\.\.)\s*(.+)$/u', $scalar, $matches) === 1) {
            return [
                'from' => self::normalizeScalar($matches[1]),
                'to' => self::normalizeScalar($matches[2]),
            ];
        }

        return [
            'from' => $scalar,
            'to' => '',
        ];
    }

    private static function isDateRangeAssoc(array $value): bool {
        return array_key_exists('from', $value)
            || array_key_exists('to', $value)
            || array_key_exists('date_from', $value)
            || array_key_exists('date_to', $value)
            || array_key_exists('start', $value)
            || array_key_exists('end', $value);
    }

    private static function dateRangeHasValue(array $range): bool {
        return trim((string) ($range['from'] ?? '')) !== '' || trim((string) ($range['to'] ?? '')) !== '';
    }

    public static function normalizeFileReferenceList(mixed $value): array {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return [];
            }

            if ($value[0] === '[' || $value[0] === '{') {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    return self::normalizeFileReferenceList($decoded);
                }
            }

            if (str_contains($value, ',')) {
                $tokens = [];
                foreach (explode(',', $value) as $item) {
                    foreach (self::normalizeFileReferenceList($item) as $token) {
                        $tokens[$token] = $token;
                    }
                }
                return array_values($tokens);
            }

            return [$value];
        }

        if (!is_array($value)) {
            $scalar = trim((string) $value);
            return $scalar === '' ? [] : [$scalar];
        }

        $tokens = [];
        foreach ($value as $item) {
            foreach (self::normalizeFileReferenceList($item) as $token) {
                $tokens[$token] = $token;
            }
        }

        return array_values($tokens);
    }

    private static function normalizeFileReferenceValue(mixed $value, bool $multiple, bool $preservePositions = false): string|array {
        if ($multiple && is_array($value) && ($preservePositions || self::containsNestedArray($value))) {
            $normalizedTree = self::normalizeNestedFileReferenceTree($value, $preservePositions);
            return is_array($normalizedTree) ? $normalizedTree : [];
        }
        $references = self::normalizeFileReferenceList($value);
        if ($multiple) {
            return $references;
        }

        return $references === [] ? '' : (string) reset($references);
    }

    private static function containsNestedArray(array $value): bool {
        foreach ($value as $item) {
            if (is_array($item)) {
                return true;
            }
        }
        return false;
    }

    private static function normalizeNestedScalarTree(mixed $value, bool $preservePositions = false): string|array {
        if (!is_array($value)) {
            return self::normalizeScalar($value);
        }

        $normalized = [];
        foreach ($value as $item) {
            $normalizedItem = self::normalizeNestedScalarTree($item, $preservePositions);
            if (!$preservePositions && ($normalizedItem === '' || $normalizedItem === [])) {
                continue;
            }
            $normalized[] = $normalizedItem;
        }
        return array_values($normalized);
    }

    private static function normalizeNestedFileReferenceTree(mixed $value, bool $preservePositions = false): string|array {
        if (!is_array($value)) {
            $references = self::normalizeFileReferenceList($value);
            if ($references === []) {
                return '';
            }
            return count($references) === 1 ? (string) reset($references) : array_values($references);
        }

        $normalized = [];
        foreach ($value as $item) {
            $normalizedItem = self::normalizeNestedFileReferenceTree($item, $preservePositions);
            if (!$preservePositions && ($normalizedItem === '' || $normalizedItem === [])) {
                continue;
            }
            $normalized[] = $normalizedItem;
        }
        return array_values($normalized);
    }

    private static function normalizeScalar(mixed $value): string {
        return SysClass::ee_normalizeTextForStorage($value);
    }

    private static function normalizeDisplayText(mixed $value): string {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!is_array($item) && !is_object($item)) {
                    $item = trim((string) $item);
                    if ($item !== '') {
                        return $item;
                    }
                }
            }
            return '';
        }
        if (is_object($value) || $value === null) {
            return '';
        }
        return trim((string) $value);
    }

    private static function normalizeChoiceTokens(mixed $value): array {
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return [];
            }
            if ($value[0] === '[' || $value[0] === '{') {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    $value = $decoded;
                }
            }
        }

        if (is_array($value)) {
            $tokens = [];
            foreach ($value as $item) {
                if (is_array($item)) {
                    if (isset($item['key']) && !is_array($item['key']) && !is_object($item['key'])) {
                        $item = $item['key'];
                    } elseif (array_key_exists('value', $item) && !is_array($item['value']) && !is_object($item['value'])) {
                        $item = $item['value'];
                    } elseif (array_key_exists('default', $item) && !is_array($item['default']) && !is_object($item['default'])) {
                        $item = $item['default'];
                    } elseif (array_key_exists('label', $item) && !is_array($item['label']) && !is_object($item['label'])) {
                        $item = $item['label'];
                    } else {
                        continue;
                    }
                }
                if (is_object($item)) {
                    continue;
                }
                $item = trim((string) $item);
                if ($item !== '') {
                    $tokens[$item] = $item;
                }
            }
            return array_values($tokens);
        }

        $scalar = trim((string) $value);
        if ($scalar === '') {
            return [];
        }

        if (str_contains($scalar, '{|}') || str_contains($scalar, '{*}') || str_contains($scalar, '=')) {
            $legacy = self::parseLegacySelectPayload($scalar, [], 1);
            return $legacy['selected'] ?? [];
        }

        if (str_contains($scalar, ',')) {
            $tokens = [];
            foreach (explode(',', $scalar) as $item) {
                $item = trim((string) $item);
                if ($item !== '') {
                    $tokens[$item] = $item;
                }
            }
            return array_values($tokens);
        }

        return [$scalar];
    }

    private static function finalizeChoiceSelection(array $selectedKeys, array $options, string $type, int $multiple): array {
        $allowedKeys = [];
        foreach ($options as $option) {
            if (!is_array($option)) {
                continue;
            }
            $key = trim((string) (($option['key'] ?? '') !== '' ? ($option['key'] ?? '') : ($option['value'] ?? '')));
            if ($key !== '') {
                $allowedKeys[$key] = true;
            }
        }

        $selectedKeys = array_values(array_filter(
            array_unique(array_map('strval', $selectedKeys)),
            static fn(string $key): bool => isset($allowedKeys[$key])
        ));

        if ($type === 'radio') {
            return $selectedKeys === [] ? [] : [reset($selectedKeys)];
        }
        if ($type === 'select' && $multiple === 0) {
            return $selectedKeys === [] ? [] : [reset($selectedKeys)];
        }
        return $selectedKeys;
    }

    private static function normalizeIndexedSelectionTokens(mixed $value): array {
        $tokens = [];
        if (!is_array($value)) {
            if ($value === null || $value === '') {
                return [];
            }
            $value = [$value];
        }

        foreach ($value as $item) {
            $item = trim((string) $item);
            if ($item !== '' && ctype_digit($item)) {
                $tokens[(int) $item] = true;
            }
        }

        return $tokens;
    }

    private static function indexByUid(array $items, bool $includeLegacy = true): array {
        $indexed = [];
        foreach (array_values($items) as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $uid = trim((string) ($item['uid'] ?? ''));
            if ($uid === '') {
                if (!$includeLegacy) {
                    continue;
                }
                $uid = 'legacy_' . $index;
            }
            if (!isset($indexed[$uid])) {
                $indexed[$uid] = $item;
            }
        }
        return $indexed;
    }

    private static function resolveMultipleFlag(string $type, mixed $value): int {
        if ($type === 'repeatable-group') {
            return 1;
        }
        if ($type === 'radio') {
            return 0;
        }
        if ($type === 'checkbox') {
            return 1;
        }
        return self::toFlag($value);
    }

    private static function toFlag(mixed $value): int {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_numeric($value)) {
            return ((int) $value) > 0 ? 1 : 0;
        }
        $value = strtolower(trim((string) $value));
        return in_array($value, ['1', 'on', 'yes', 'true'], true) ? 1 : 0;
    }

    private static function normalizeOptionKey(string $candidate, int $index, array $usedKeys): string {
        $candidate = self::slugifyKey($candidate);
        if ($candidate === '') {
            $candidate = 'option-' . ($index + 1);
        }
        $base = $candidate;
        $suffix = 2;
        while (isset($usedKeys[$candidate])) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }
        return $candidate;
    }

    private static function slugifyKey(string $value): string {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (class_exists('\Transliterator')) {
            $transliterator = \Transliterator::create('Any-Latin; Latin-ASCII; [\u0080-\u7fff] remove');
            if ($transliterator) {
                $value = (string) $transliterator->transliterate($value);
            }
        }
        $value = function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
        // Preserve explicit machine keys like "pending_review" instead of rewriting them
        // to "pending-review". This keeps stable identifiers intact for hooks, workflows
        // and any project-level integration logic built on top of CMS choice fields.
        $value = preg_replace('/[^a-z0-9_]+/u', '-', $value) ?? '';
        $value = trim($value, '-_');
        return $value;
    }

    private static function findExistingOptionKey(array $existingOptions, string $label, int $index): string {
        foreach ($existingOptions as $existingOption) {
            if (!is_array($existingOption)) {
                continue;
            }
            if (trim((string) ($existingOption['label'] ?? '')) === $label) {
                $key = trim((string) ($existingOption['key'] ?? ''));
                if ($key !== '') {
                    return $key;
                }
            }
        }

        if (isset($existingOptions[$index]) && is_array($existingOptions[$index])) {
            $key = trim((string) ($existingOptions[$index]['key'] ?? ''));
            if ($key !== '') {
                return $key;
            }
        }

        return '';
    }
}
