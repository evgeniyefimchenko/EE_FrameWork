<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

/**
 * @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-intent transfer declarations while preserving instance data
 */
final class ContentModelPackage {
    private const DEFINITIONS = [
        'property_types' => [Constants::PROPERTY_TYPES_TABLE, 'type_id', ['name', 'status', 'fields', 'description']],
        'properties' => [Constants::PROPERTIES_TABLE, 'property_id', ['name', 'type', 'status', 'sort', 'default_values', 'is_multiple', 'is_required', 'search_enabled_default', 'description', 'entity_type']],
        'property_sets' => [Constants::PROPERTY_SETS_TABLE, 'set_id', ['name', 'description']],
        'category_types' => [Constants::CATEGORIES_TYPES_TABLE, 'type_id', ['name', 'parent', 'description']],
        'owners' => [Constants::CATEGORIES_TABLE, 'category_id', ['name', 'type', 'parent']],
    ];
    private const LINKS = [
        'set_properties' => [Constants::PROPERTY_SET_TO_PROPERTIES_TABLE, 'property_sets', 'set_id', 'properties', 'property_id'],
        'category_type_sets' => [Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE, 'category_types', 'type_id', 'property_sets', 'set_id'],
        'role_sets' => [Constants::USER_ROLE_TO_PROPERTY_SET_TABLE, 'roles', 'role_id', 'property_sets', 'set_id'],
    ];
    private SafeMySQL $db;
    private array $ids = [];
    private array $keys = [];
    private array $registered = [];
    private array $extensions = [];

    public function __construct(private string $language) {
        if (!in_array($language, ee_get_content_lang_codes(), true)) {
            throw new \InvalidArgumentException("Unknown content language: $language");
        }
        $this->db = SafeMySQL::gi();
    }

    public function run(string $mode, array $package = []): array {
        if (!in_array($mode, ['export', 'plan', 'apply'], true)) {
            throw new \InvalidArgumentException('Unknown model package mode.');
        }
        if ($this->db->getOne('SELECT @@session.in_transaction')) {
            throw new \LogicException('A model package requires its own transaction.');
        }
        $this->db->query($mode === 'plan' ? 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' : 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $this->db->query($mode === 'plan' ? 'START TRANSACTION READ ONLY' : 'START TRANSACTION');
        try {
            $current = $this->snapshot($mode === 'export');
            if ($mode === 'export') {
                $this->plan($current, $current);
                $result = $current;
            } else {
                $actions = $this->plan($current, $package);
                if ($mode === 'apply') {
                    foreach ($actions as $action) {
                        $this->write($action, $package);
                    }
                    // Pin the original key on reused, previously unregistered definitions as well.
                    foreach (self::DEFINITIONS as $section => $_) {
                        foreach ($package[$section] as $key => $_row) {
                            $this->remember($section, $this->ids[$section][$key], $key);
                        }
                    }
                }
                $result = ['mode' => $mode, 'language_code' => $this->language, 'changes' => $actions,
                    'impact' => array_values(array_column($this->extensions, 'impact'))];
            }
            $this->db->query('COMMIT');
        } catch (\Throwable $e) {
            $this->db->query('ROLLBACK');
            throw $e;
        } finally {
            StorageCategoryService::clearCache();
        }
        if ($mode === 'apply' && $result['changes'] !== []) {
            schedulePublicHtmlCacheClear('content_model_apply', ['language_code' => $this->language]);
        }
        return $result;
    }

    private function option(string $section, int $id): string {
        return ContentModelKeys::option($this->language, $section, $id);
    }

    private function remember(string $section, int $id, string $key): void {
        $option = $this->option($section, $id);
        if (!isset($this->registered[$option])) {
            SysClass::setOption($option, $key);
            $this->registered[$option] = $key;
        }
    }

    private function key(string $section, int $id): string {
        return $this->keys[$section][$id] ?? throw new \DomainException("Missing local $section reference: $id ({$this->language}).");
    }

    private function snapshot(bool $remember): array {
        $this->registered = $this->db->getIndCol('option_key', 'SELECT option_key, option_value FROM ?n WHERE option_key LIKE ?s',
            Constants::GLOBAL_OPTIONS, "content.model.{$this->language}.%");
        $this->keys = $this->ids = [];
        $doc = ['schema' => 'ee_content_model', 'version' => 1, 'language_code' => $this->language];
        $bindings = ContentBindingService::listBindings($this->language);
        $ownerIds = array_unique(array_merge(StorageCategoryService::rootIds(), array_column($bindings, 'category_id')));
        foreach (self::DEFINITIONS as $section => [$table, $idField, $columns]) {
            $prefix = "content.model.{$this->language}.$section.";
            $reserved = array_fill_keys(array_filter($this->registered, static fn($option) => str_starts_with($option, $prefix), ARRAY_FILTER_USE_KEY), true);
            $select = array_map(fn($field) => match ($field) {
                'name' => $section === 'owners' ? 'title' : 'name',
                'parent' => $section === 'owners' ? 'parent_id' : 'parent_type_id',
                'type' => 'type_id',
                default => $field
            }, $columns);
            $select[] = $idField;
            $filter = '';
            if ($section === 'owners') {
                array_push($select, 'status', 'search_enabled');
                $filter = $this->db->parse(' AND category_id IN (?a)', $ownerIds);
            }
            $rows = $this->db->getAll('SELECT ' . implode(', ', $select) . " FROM ?n WHERE language_code = ?s$filter ORDER BY ?n",
                $table, $this->language, $idField);
            $doc[$section] = [];
            $portableRows = [];
            foreach ($rows as $row) {
                $id = (int) $row[$idField];
                $name = $row['name'] ?? $row['title'];
                $type = match ($section) {
                    'properties' => $this->key('property_types', (int) $row['type_id']),
                    'owners' => $this->key('category_types', (int) $row['type_id']),
                    default => ''
                };
                if ($section === 'owners') {
                    if ($row['status'] !== 'hidden' || (int) $row['search_enabled'] !== 0) {
                        throw new \DomainException("Storage owner is visible or searchable: $name");
                    }
                }
                $identity = $this->registered[$this->option($section, $id)] ?? ContentModelKeys::candidate($section, $type, $name, $reserved);
                $reserved[$identity] = true;
                self::identifier($identity);
                if (isset($this->ids[$section][$identity])) {
                    throw new \DomainException("Duplicate model key: $section/$identity");
                }
                $this->ids[$section][$identity] = $id;
                $this->keys[$section][$id] = $identity;
                if ($remember) {
                    $this->remember($section, $id, $identity);
                }
                $portableRows[$identity] = [$name, $type, $row];
            }
            foreach ($portableRows as $key => [$name, $type, $row]) {
                foreach ($columns as $field) {
                    $doc[$section][$key][$field] = match ($field) {
                        'type' => $type,
                        'name' => $name,
                        'parent' => ($parent = (int) ($row['parent_type_id'] ?? $row['parent_id'] ?? 0)) ? $this->key($section, $parent) : null,
                        'fields', 'default_values' => json_decode($row[$field], true, flags: JSON_THROW_ON_ERROR),
                        'is_required', 'is_multiple', 'search_enabled_default', 'sort' => (int) $row[$field],
                        default => $row[$field]
                    };
                }
            }
            ksort($doc[$section], SORT_STRING);
        }
        foreach ($this->db->getAll('SELECT role_id, role_key FROM ?n', Constants::USERS_ROLES_TABLE) as $row) {
            $this->keys['roles'][(int) $row['role_id']] = $row['role_key'];
            $this->ids['roles'][$row['role_key']] = (int) $row['role_id'];
        }
        foreach (self::LINKS as $section => [$table, $left, $leftId, $right, $rightId]) {
            $doc[$section] = [];
            $filter = $left === 'roles' ? $right : $left;
            $column = $left === 'roles' ? $rightId : $leftId;
            $rows = $this->db->getAll("SELECT l.$leftId, l.$rightId FROM ?n l JOIN ?n f ON f.$column = l.$column WHERE f.language_code = ?s",
                $table, self::DEFINITIONS[$filter][0], $this->language);
            foreach ($rows as $row) {
                $doc[$section][$this->key($left, (int) $row[$leftId])][] = $this->key($right, (int) $row[$rightId]);
            }
            ksort($doc[$section], SORT_STRING);
            foreach ($doc[$section] as &$members) {
                sort($members, SORT_STRING);
            }
            unset($members);
        }
        $doc['bindings'] = [];
        foreach ($bindings as $b) {
            $doc['bindings'][$b['key']] = [
                'owner' => $this->key('owners', $b['category_id']), 'set' => $this->key('property_sets', $b['set_id']),
                'property' => $this->key('properties', $b['property_id']), 'field_uid' => $b['field_uid']
            ];
        }
        return $doc;
    }

    private static function identifier(mixed $value): void {
        if (!is_string($value) || !preg_match('/^[a-z][a-z0-9_.-]{0,159}$/D', $value)) {
            throw new \DomainException('Invalid portable identifier.');
        }
    }

    private static function columns(mixed $row, array $fields, string $path): void {
        if (!is_array($row) || array_diff($fields, array_keys($row)) || array_diff(array_keys($row), $fields)) {
            throw new \DomainException("Invalid fields in $path. Expected: " . implode(', ', $fields));
        }
    }

    private static function parentOrder(array $rows, string $section): array {
        $ordered = $visiting = [];
        $visit = function ($key) use (&$visit, &$ordered, &$visiting, $rows, $section) {
            if (isset($ordered[$key])) {
                return;
            }
            if (isset($visiting[$key]) || !isset($rows[$key])) {
                throw new \DomainException("Cycle or missing parent in $section/$key");
            }
            $visiting[$key] = true;
            if (($parent = $rows[$key]['parent']) !== null) {
                self::identifier($parent);
                $visit($parent);
            }
            unset($visiting[$key]);
            $ordered[$key] = $rows[$key];
        };
        foreach (array_keys($rows) as $key) {
            $visit($key);
        }
        return $ordered;
    }

    private function plan(array $current, array $package): array {
        $this->extensions = [];
        $remove = $package['remove'] ?? [];
        unset($package['remove']);
        self::columns($package, array_keys($current), 'package');
        if ($package['schema'] !== 'ee_content_model' || $package['version'] !== 1 || $package['language_code'] !== $this->language) {
            throw new \DomainException('Unsupported schema, version or language.');
        }
        if (!is_array($remove) || array_diff(array_keys($remove), array_keys(self::LINKS))) {
            throw new \DomainException('Only individual set memberships and assignments can be removed.');
        }
        $actions = $ownerActions = [];
        $merged = $current;
        foreach (self::DEFINITIONS as $section => [, , $columns]) {
            if (!is_array($package[$section])) {
                throw new \DomainException("Invalid definitions: $section");
            }
            foreach ($package[$section] as $key => $row) {
                self::identifier($key);
                self::columns($row, $columns, "$section/$key");
                $this->validateRow($section, $key, $row, $current, $package);
            }
            $merged[$section] = array_replace($current[$section], $package[$section]);
            $ordered = in_array($section, ['category_types', 'owners'], true)
                ? self::parentOrder($merged[$section], $section) : $merged[$section];
            $names = [];
            foreach ($ordered as $key => $row) {
                $identity = mb_strtolower($row['name']);
                $type = $row['type'] ?? '';
                if (isset($names[$type][$identity])) {
                    throw new \DomainException("Duplicate name: $section/{$row['name']}");
                }
                $names[$type][$identity] = true;
                if (!isset($package[$section][$key])) {
                    continue;
                }
                $old = $current[$section][$key] ?? null;
                if ($old !== null) {
                    $changed = array_values(array_filter($columns, fn($col) => !self::same($old[$col], $row[$col])));
                    if ($section === 'properties' && in_array('default_values', $changed, true)) {
                        // Compare the meaning of the old slots, including abbreviated package defaults.
                        $fields = $current['property_types'][$old['type']]['fields'];
                        $defaults = static fn(array $input) => PropertyFieldContract::normalizeDefaultFieldsForStorage(
                            $input, $fields, $old, $old['default_values']);
                        if (self::same($defaults($old['default_values']), $defaults($row['default_values']))) {
                            $changed = array_values(array_diff($changed, ['default_values']));
                        }
                    }
                    if (!$changed) {
                        continue;
                    }
                    $editable = $section === 'owners' ? [] : ['name', 'description', 'sort'];
                    if ($section === 'property_types' && in_array('fields', $changed, true)) {
                        $this->extensions[$key] = $this->planExtension($key, $old, $row, $current, $package);
                        $editable[] = 'fields';
                    }
                    if (array_diff($changed, $editable)) {
                        throw new \DomainException("Conflicting existing definition $section/$key: " . implode(', ', $changed) . '. Use a reviewed model migration.');
                    }
                }
                $this->guardName($section, $key, $row);
                $action = ['op' => $old ? 'update' : 'create', 'section' => $section, 'key' => $key];
                if ($old) {
                    $action['fields'] = $changed;
                }
                if ($section === 'owners') {
                    $ownerActions[] = $action;
                } else {
                    $actions[] = $action;
                }
            }
        }
        foreach (self::LINKS as $section => [, $left, , $right]) {
            foreach (['add' => $package[$section], 'remove' => $remove[$section] ?? []] as $op => $groups) {
                if (!is_array($groups)) {
                    throw new \DomainException("Invalid link groups: $section");
                }
                foreach ($groups as $key => $members) {
                    if ($left !== 'roles') {
                        self::identifier($key);
                    }
                    $leftEntities = $left === 'roles' ? ($this->ids['roles'] ?? []) : $merged[$left];
                    if (!isset($leftEntities[$key]) || !is_array($members) || !array_is_list($members)) {
                        throw new \DomainException("Unknown or invalid $left/$key in $section");
                    }
                    $seen = [];
                    foreach ($members as $member) {
                        self::identifier($member);
                        if (!isset($merged[$right][$member]) || isset($seen[$member])) {
                            throw new \DomainException("Unknown or duplicate $right/$member in $section/$key");
                        }
                        $seen[$member] = true;
                        if ($op === 'remove' && in_array($member, $package[$section][$key] ?? [], true)) {
                            throw new \DomainException("Both add and remove requested: $section/$key/$member");
                        }
                        $list = $merged[$section][$key] ?? [];
                        $present = in_array($member, $list, true);
                        if (($op === 'add') === $present) {
                            continue;
                        }
                        if ($op === 'remove') {
                            $this->guardRemoval($section, $key, $member);
                            $list = array_values(array_diff($list, [$member]));
                        } else {
                            $list[] = $member;
                        }
                        $merged[$section][$key] = $list;
                        $actions[] = ['op' => $op, 'section' => $section, 'key' => $key, 'member' => $member];
                    }
                }
            }
        }
        array_push($actions, ...$ownerActions);
        if (!is_array($package['bindings'])) {
            throw new \DomainException('Invalid bindings.');
        }
        foreach (array_replace($current['bindings'], $package['bindings']) as $key => $binding) {
            self::columns($binding, ['owner', 'set', 'property', 'field_uid'], "bindings/$key");
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/D', $key) || strlen("content.binding.{$this->language}.$key") > 255) {
                throw new \DomainException('Invalid binding key.');
            }
            foreach (['owner', 'set', 'property'] as $ref) {
                self::identifier($binding[$ref]);
            }
            $this->checkBinding($key, $binding, $merged);
            if (isset($current['bindings'][$key])) {
                if (!self::same($current['bindings'][$key], $binding)) {
                    throw new \DomainException("Binding already points to another field: $key");
                }
            } else {
                $actions[] = ['op' => 'bind', 'section' => 'bindings', 'key' => $key];
            }
        }
        return $actions;
    }

    private function planExtension(string $key, array $before, array $after, array $current, array $package): array {
        $oldFields = PropertyFieldContract::decodeFieldList($before['fields']);
        $newFields = PropertyFieldContract::decodeFieldList($after['fields']);
        if (!array_is_list($after['fields']) || count($after['fields']) !== count($newFields)
            || count($newFields) <= count($oldFields) || !self::same($oldFields, array_slice($newFields, 0, count($oldFields)))) {
            throw new \DomainException("Only appending optional fields is supported for property_types/$key.");
        }
        $added = [];
        $occupied = array_column(PropertyFieldContract::normalizeTypeFields($oldFields), null, 'uid');
        foreach (array_slice($newFields, count($oldFields)) as $field) {
            $uid = $field['uid'] ?? null;
            self::identifier($uid);
            if (isset($occupied[$uid]) || str_starts_with($uid, 'legacy_') || array_diff(array_keys($field), ['uid', 'type', 'required'])
                || !in_array($field['required'] ?? 0, [0, false], true)) {
                throw new \DomainException("Expected a new optional field with an explicit UID in property_types/$key.");
            }
            $added[$uid] = ['uid' => $uid, 'type' => $field['type'], 'required' => 0];
        }
        $overrides = [];
        foreach ($current['properties'] as $propertyKey => $property) {
            if ($property['type'] !== $key) {
                continue;
            }
            $oldDefaults = PropertyFieldContract::normalizeDefaultFieldsForStorage(
                $property['default_values'], $oldFields, $property, $property['default_values']);
            if (array_intersect_key($added, array_column($oldDefaults, null, 'uid'))) {
                throw new \DomainException("New UID collides with an existing field of properties/$propertyKey.");
            }
            $declared = $package['properties'][$propertyKey]['default_values'] ?? [];
            foreach (PropertyFieldContract::decodeFieldList($declared) as $index => $field) {
                $uid = $field['uid'] ?? ($newFields[$index]['uid'] ?? null);
                if (!isset($added[$uid])) {
                    continue;
                }
                if (!in_array($field['required'] ?? 0, [false, 0, '0'], true)) {
                    throw new \DomainException("New field properties/$propertyKey/$uid must be optional.");
                }
                $overrides[$this->ids['properties'][$propertyKey]][$uid] = $field + $added[$uid];
            }
        }
        $typeId = $this->ids['property_types'][$key];
        $impact = SysClass::getModelObject('admin', 'm_property_lifecycle')->getPropertyTypeImpact($typeId);
        return [
            'before' => $before, 'added' => $added, 'defaults' => $overrides,
            'impact' => ['section' => 'property_types', 'key' => $key, 'added_field_uids' => array_keys($added)] + $impact,
        ];
    }

    private static function same(mixed $a, mixed $b): bool {
        if (!is_array($a) || !is_array($b)) {
            return $a === $b;
        }
        if (array_is_list($a) !== array_is_list($b) || count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $key => $value) {
            if (!array_key_exists($key, $b) || !self::same($value, $b[$key])) {
                return false;
            }
        }
        return true;
    }

    private function validateRow(string $section, string $key, array $row, array $current, array $package): void {
        $path = "$section/$key";
        if (!is_string($row['name']) || trim($row['name']) === '' || mb_strlen($row['name']) > 255) {
            throw new \DomainException("Invalid name: $path");
        }
        if (isset($row['description']) && (!is_string($row['description']) || ($section !== 'property_sets' && mb_strlen($row['description']) > 1000))) {
            throw new \DomainException("Invalid description: $path");
        }
        if (array_key_exists('status', $row) && !in_array($row['status'], ['active', 'hidden', 'disabled'], true)) {
            throw new \DomainException("Invalid status: $path");
        }
        if (isset($row['parent'])) {
            self::identifier($row['parent']);
        }
        if (array_key_exists('type', $row)) {
            self::identifier($row['type']);
            $target = $section === 'owners' ? 'category_types' : 'property_types';
            if (!isset($current[$target][$row['type']]) && !isset($package[$target][$row['type']])) {
                throw new \DomainException("Unresolved type: $path");
            }
        }
        if ($section === 'properties') {
            foreach (['is_multiple', 'is_required', 'search_enabled_default'] as $flag) {
                if (!in_array($row[$flag], [0, 1], true)) {
                    throw new \DomainException("Invalid $flag in $path");
                }
            }
            if (!is_int($row['sort']) || $row['sort'] < 0 || $row['sort'] > 4294967295 || !is_array($row['default_values']) ||
                !in_array($row['entity_type'], ['category', 'page', 'user', 'all'], true)) {
                throw new \DomainException("Invalid property metadata: $path");
            }
            $type = $package['property_types'][$row['type']] ?? $current['property_types'][$row['type']];
            self::portableDefaults($row, $type['fields'], $path);
        }
        if ($section === 'property_types') {
            if (!is_array($row['fields']) || !$row['fields']) {
                throw new \DomainException("Invalid property field list: $path");
            }
            $uids = [];
            foreach (PropertyFieldContract::decodeFieldList($row['fields']) as $field) {
                if (!is_array($field) || !PropertyFieldContract::isSupportedFieldType((string) ($field['type'] ?? ''))) {
                    throw new \DomainException("Unknown property field type: $path");
                }
                if (isset($field['uid'])) {
                    $uid = $field['uid'];
                    if (!is_string($uid) || trim($uid) === '' || isset($uids[$uid])) {
                        throw new \DomainException("Duplicate or invalid field UID: $path");
                    }
                    $uids[$uid] = true;
                }
            }
        }
    }

    // Use the target's collation, including accent and padding rules, to detect occupied names.
    private function guardName(string $section, string $key, array $row): void {
        [$table, $idField] = self::DEFINITIONS[$section];
        $nameField = $section === 'owners' ? 'title' : 'name';
        $filter = '';
        if (isset($row['type'])) {
            $target = $section === 'owners' ? 'category_types' : 'property_types';
            $typeId = $this->ids[$target][$row['type']] ?? null;
            if ($typeId === null) {
                return;
            }
            $filter = $this->db->parse(' AND type_id = ?i', $typeId);
        }
        $id = $this->db->getOne("SELECT ?n FROM ?n WHERE ?n = ?s AND language_code = ?s$filter",
            $idField, $table, $nameField, $row['name'], $this->language);
        if ($id && (int) $id !== ($this->ids[$section][$key] ?? null)) {
            throw new \DomainException("Name belongs to another $section record: {$row['name']}");
        }
    }

    private static function portableDefaults(array $property, array $fields, string $path): void {
        $typeFields = PropertyFieldContract::decodeFieldList($fields);
        $orderedSlots = PropertyFieldContract::normalizeTypeFields($typeFields);
        $typeSlots = array_column($orderedSlots, null, 'uid');
        $seen = [];
        $claimedSlots = [];
        foreach (PropertyFieldContract::decodeFieldList($property['default_values']) as $index => $field) {
            $slot = $orderedSlots[$index]['uid'] ?? null;
            if (array_key_exists('type_uid', $field) && (!isset($field['uid']) || !is_string($field['type_uid']))) {
                throw new \DomainException("Invalid legacy type field: $path");
            }
            if (isset($field['uid'])) {
                $uid = $field['uid'];
                if (!is_string($uid) || trim($uid) === '' || isset($seen[$uid])) {
                    throw new \DomainException("Invalid or duplicate property field UID: $path");
                }
                $seen[$uid] = true;
                $requestedSlot = $field['type_uid'] ?? $uid;
                if (isset($field['type_uid']) && (!preg_match('/^legacy_\d+$/D', $requestedSlot)
                    || !isset($typeSlots[$requestedSlot]) || (isset($typeSlots[$uid]) && $requestedSlot !== $uid))) {
                    throw new \DomainException("Invalid legacy type field: $path/$uid");
                }
                if (isset($typeSlots[$requestedSlot])) {
                    $slot = $requestedSlot;
                } elseif (isset($typeFields[$index]['uid'])) {
                    throw new \DomainException("Unknown type field: $path/$uid");
                }
            }
            $definition = $typeSlots[$slot] ?? null;
            if ($definition === null || isset($claimedSlots[$slot]) || (isset($field['type']) && $field['type'] !== $definition['type'])) {
                throw new \DomainException("Default field does not match the property type: $path");
            }
            $claimedSlots[$slot] = true;
            if (isset($field['fields'])) {
                $children = [];
                foreach (PropertyFieldContract::decodeFieldList($field['fields']) as $child) {
                    $uid = $child['uid'] ?? null;
                    if ($uid !== null && (!is_string($uid) || trim($uid) === '' || isset($children[$uid]))) {
                        throw new \DomainException("Invalid or duplicate child field UID: $path");
                    }
                    if ($uid !== null) {
                        $children[$uid] = true;
                    }
                    if (!PropertyFieldContract::isSupportedFieldType($child['type'] ?? '') || in_array($child['type'], ['file', 'image', 'repeatable-group'], true)) {
                        throw new \DomainException("Unsupported repeatable-group child type: $path");
                    }
                }
            }
            $type = $definition['type'];
            if (in_array($type, ['file', 'image'], true) &&
                (PropertyFieldContract::normalizeFileReferenceList($field['default'] ?? []) ||
                 PropertyFieldContract::normalizeFileReferenceList($field['value'] ?? []))) {
                throw new \DomainException("Nonempty media default needs a separate asset migration: $path");
            }
        }
    }

    private function checkBinding(string $key, array $b, array $model): void {
        $owner = $model['owners'][$b['owner']] ?? null;
        $property = $model['properties'][$b['property']] ?? null;
        if (!$owner || !$property || !in_array($property['entity_type'], ['all', 'category'], true)
            || !in_array($b['property'], $model['set_properties'][$b['set']] ?? [], true)) {
            throw new \DomainException("Unresolved owner or property assignment: $key");
        }
        for ($type = $owner['type']; $type !== null; $type = $model['category_types'][$type]['parent']) {
            if (in_array($b['set'], $model['category_type_sets'][$type] ?? [], true)) {
                $fields = PropertyFieldContract::decodeFieldList($model['property_types'][$property['type']]['fields']);
                foreach (PropertyFieldContract::buildRuntimeFields($property['default_values'], [], $fields, $property) as $i => $field) {
                    $typeUid = $fields[$i]['uid'] ?? '';
                    if ($field['uid'] === $b['field_uid'] && ($typeUid === '' || $typeUid === ($field['type_uid'] ?? $field['uid']))) {
                        return;
                    }
                }
                throw new \DomainException("Unknown binding field UID: $key");
            }
        }
        throw new \DomainException("Set is not assigned to the storage owner: $key");
    }

    private function guardRemoval(string $section, string $key, string $member): void {
        $setId = $this->ids['property_sets'][$section === 'set_properties' ? $key : $member];
        $filter = match ($section) {
            'set_properties' => $this->db->parse(' AND property_id = ?i', $this->ids['properties'][$member]),
            'role_sets' => " AND entity_type = 'user'",
            default => " AND entity_type IN ('page','category')"
        };
        if ($this->db->getOne('SELECT 1 FROM ?n WHERE set_id = ?i AND language_code = ?s' . $filter . ' LIMIT 1',
            Constants::PROPERTY_VALUES_TABLE, $setId, $this->language)) {
            throw new \DomainException("Removal could orphan stored values: $section/$key/$member");
        }
    }

    private function write(array $action, array $package): void {
        ['op' => $op, 'section' => $section, 'key' => $key] = $action;
        if (isset(self::LINKS[$section])) {
            [$table, $left, $leftId, $right, $rightId] = self::LINKS[$section];
            $a = $this->ids[$left][$key];
            $b = $this->ids[$right][$action['member']];
            if ($op === 'add') {
                $this->db->query("INSERT INTO ?n ($leftId, $rightId) VALUES (?i, ?i)", $table, $a, $b);
            } else {
                $this->db->query("DELETE FROM ?n WHERE $leftId = ?i AND $rightId = ?i", $table, $a, $b);
            }
            return;
        }
        $row = $package[$section][$key];
        if ($section === 'bindings') {
            ContentBindingService::bind($key, $this->ids['owners'][$row['owner']], $this->ids['property_sets'][$row['set']],
                $this->ids['properties'][$row['property']], $row['field_uid'], $this->language);
            return;
        }
        [$table, $idField] = self::DEFINITIONS[$section];
        if ($op === 'update') {
            $data = array_intersect_key($row, array_flip($action['fields']));
            if ($section === 'property_types' && isset($data['fields'])) {
                $data['fields'] = json_encode($data['fields'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            $this->db->query('UPDATE ?n SET ?u WHERE ?n = ?i AND language_code = ?s', $table,
                $data, $idField, $this->ids[$section][$key], $this->language);
            if ($section === 'property_types' && isset($this->extensions[$key])) {
                $extension = $this->extensions[$key];
                $after = $row + ['optional_added_fields' => $extension['added'], 'added_defaults_by_property' => $extension['defaults']];
                $rebuilt = SysClass::getModelObject('admin', 'm_property_lifecycle')->dispatchPropertyTypeRebuild(
                    $this->ids[$section][$key], $extension['before'], $after, ['force_sync' => true]);
                if (($rebuilt['status'] ?? '') !== 'completed' || empty($rebuilt['success'])) {
                    throw new \DomainException("Could not complete property type rebuild for $key. Finish pending lifecycle jobs and retry.");
                }
            }
            return;
        }
        if ($section === 'owners') {
            $result = SysClass::getModelObject('admin', 'm_categories')->createStorageCategory([
                'title' => $row['name'], 'type_id' => $this->ids['category_types'][$row['type']],
                'parent_id' => $row['parent'] === null ? null : $this->ids['owners'][$row['parent']],
            ], $this->language);
            if (!$result->isSuccess()) {
                throw new \DomainException($result->getMessage('Could not create storage owner.'));
            }
            $id = $result->getId();
        } else {
            $data = ['language_code' => $this->language];
            foreach ($row as $field => $value) {
                switch ($field) {
                    case 'type': $data['type_id'] = $this->ids['property_types'][$value]; break;
                    case 'parent': $data['parent_type_id'] = $value === null ? null : $this->ids['category_types'][$value]; break;
                    case 'fields':
                    case 'default_values': $data[$field] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE); break;
                    default: $data[$field] = $value;
                }
            }
            $this->db->query('INSERT INTO ?n SET ?u', $table, $data);
            $id = (int) $this->db->insertId();
        }
        $this->ids[$section][$key] = $id;
    }
}
