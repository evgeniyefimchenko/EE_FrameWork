<?php

namespace classes\system;

use classes\plugins\SafeMySQL;

// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent read assigned schema and preserve value ownership
final class ContentApiService {

    private object $modelPages;
    private object $modelCategories;
    private object $modelCategoriesTypes;
    private object $modelProperties;

    public function __construct() {
        $this->modelPages = self::requireModel('m_pages');
        $this->modelCategories = self::requireModel('m_categories');
        $this->modelCategoriesTypes = self::requireModel('m_categories_types');
        $this->modelProperties = self::requireModel('m_properties');
    }

    private static function requireModel(string $name): object {
        $model = SysClass::getModelObject('admin', $name);
        if ($model === false) {
            throw new \RuntimeException('Failed to initialize content API model: ' . $name);
        }
        return $model;
    }

    public function getEntity(string $entityType, int $entityId, string $languageCode = ''): OperationResult {
        $entityType = $this->normalizeEntityType($entityType);
        if ($entityType === '') {
            return OperationResult::validation('Unsupported entity type.');
        }

        $languageCode = $this->normalizeLanguageCode($languageCode);
        if ($languageCode === null) {
            return OperationResult::validation('Unsupported content language.', ['field' => 'language_code']);
        }
        $db = SafeMySQL::gi();
        if ($db->getOne('SELECT @@session.in_transaction')) {
            return $this->readEntity($entityType, $entityId, $languageCode);
        }
        // Keep the row, assignments and property values in a single snapshot for the GET validator.
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        return ContentWriteTransaction::run(fn() => $this->readEntity($entityType, $entityId, $languageCode));
    }

    private function readEntity(string $entityType, int $entityId, string $languageCode): OperationResult {
        $entityData = $this->loadEntityRow($entityType, $entityId, $languageCode);
        if (!is_array($entityData)) {
            return OperationResult::failure('Entity not found.', 'entity_not_found', [
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'language_code' => $languageCode,
            ]);
        }

        return OperationResult::success($this->buildEntityPayload($entityType, $entityData, $languageCode));
    }

    public function getEntitySchema(string $entityType, int $contextId, string $languageCode = ''): OperationResult {
        $entityType = $this->normalizeEntityType($entityType);
        if ($entityType === '') {
            return OperationResult::validation('Unsupported entity type.');
        }

        $contextKey = $entityType === 'page' ? 'category_id' : 'type_id';
        if ($contextId <= 0) {
            return OperationResult::validation('A positive ' . $contextKey . ' is required.', ['field' => $contextKey]);
        }
        $languageCode = $this->normalizeLanguageCode($languageCode);
        if ($languageCode === null) {
            return OperationResult::validation('Unsupported content language.', ['field' => 'language_code']);
        }
        $context = [$contextKey => $contextId];
        $type = $this->getContextType($entityType, $context, $languageCode);
        if ($type->isFailure()) {
            return $type;
        }
        $typeId = $type->getData()['type_id'];
        $required = [$contextKey, 'title'];
        return OperationResult::success([
            'entity_type' => $entityType,
            'language_code' => $languageCode,
            'context' => $context + ['type_id' => $typeId],
            'entity_fields' => [
                'required' => $required,
                'optional' => array_values(array_diff($this->writableFields($entityType), $required)),
            ],
            'entity_defaults' => $context + ['title' => '', 'status' => 'active', 'search_enabled' => 1, 'search_scope_mask' => Constants::SEARCH_SCOPE_ALL],
            'properties' => $this->buildPropertiesPayload($entityType, $typeId, $languageCode),
        ]);
    }

    public function listEntities(string $entityType, array $query): OperationResult {
        $page = $entityType === 'page';
        $contextField = $page ? 'category_id' : 'type_id';
        $allowed = ['route', $contextField, 'language_code', 'limit', 'after_id', 'set_key', 'set_id', 'property_key', 'property_id', 'field_uid', 'value'];
        $unknown = array_values(array_diff(array_keys($query), $allowed));
        if ($unknown || (!$page && $entityType !== 'category')) {
            return OperationResult::validation('Unsupported collection or query parameter.', ['unknown' => $unknown]);
        }
        $language = strtoupper(trim(is_string($query['language_code'] ?? null) ? $query['language_code'] : ''));
        if (!in_array($language, ee_get_content_lang_codes(), true)) {
            return OperationResult::validation('Specify a supported content language.', ['field' => 'language_code']);
        }
        $context = filter_var($query[$contextField] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $after = filter_var($query['after_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $limit = filter_var($query['limit'] ?? 25, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($context === false || $after === false || $limit === false) {
            return OperationResult::validation('A positive context ID, a nonnegative cursor and a limit of 1 to 100 are required.');
        }
        $type = $this->getContextType($entityType, [$contextField => $context], $language);
        if ($type->isFailure()) {
            return $type;
        }
        $db = SafeMySQL::gi();
        $id = $page ? 'page_id' : 'category_id';
        $table = $page ? Constants::PAGES_TABLE : Constants::CATEGORIES_TABLE;
        $filter = array_intersect_key($query, array_flip(['set_key', 'set_id', 'property_key', 'property_id', 'field_uid', 'value']));
        $join = '';
        $valuesColumn = '';
        $batch = $limit;
        if ($filter !== []) {
            $filterByValue = array_key_exists('value', $filter);
            if (!is_string($filter['field_uid'] ?? null) || ($filterByValue && !is_string($filter['value']))) {
                return OperationResult::validation('A field selection requires field_uid. An exact filter also requires a string value.');
            }
            $definitions = $this->buildPropertiesPayload($entityType, $type->getData()['type_id'], $language);
            $resolved = $this->resolvePropertyAddress($filter, $definitions);
            if ($resolved->isFailure()) {
                return $resolved;
            }
            $property = $resolved->getData();
            $position = array_search($filter['field_uid'], array_column($property['fields'], 'uid'), true);
            $field = $position === false ? [] : $property['fields'][$position];
            if (!$field || !empty($field['multiple']) || !empty($field['repeatable_property'])
                || !in_array($field['type'], ['text', 'number', 'date', 'time', 'datetime-local', 'hidden', 'email', 'phone', 'textarea'], true)) {
                return OperationResult::validation('Select a scalar field assigned to this context.', ['field_uid' => $filter['field_uid']]);
            }
            $join = $db->parse(' LEFT JOIN ?n v ON v.entity_id = e.?n AND v.entity_type = ?s AND v.language_code = e.language_code
                AND v.set_id = ?i AND v.property_id = ?i', Constants::PROPERTY_VALUES_TABLE, $id, $entityType, $property['set_id'], $property['property_id']);
            $valuesColumn = ', v.property_values';
            $batch = $filterByValue ? 256 : $limit;
        }
        $rows = $db->getAll("SELECT e.?n, e.title, e.status$valuesColumn FROM ?n e$join
            WHERE e.?n = ?i AND e.language_code = ?s AND e.?n > ?i ORDER BY e.?n LIMIT ?i",
            $id, $table, $contextField, $context, $language, $id, $after, $id, $batch + 1);
        $items = [];
        $next = null;
        foreach ($rows as $offset => $row) {
            if ($offset === $batch || count($items) === $limit) {
                $next = $after;
                break;
            }
            $after = (int) $row[$id];
            $item = [$id => $after, $contextField => $context, 'language_code' => $language, 'title' => $row['title'], 'status' => $row['status']];
            if ($filter !== []) {
                $value = PropertyFieldContract::readScalarFieldValue($field, $position, $row['property_values']);
                if ($filterByValue && $value !== $filter['value']) {
                    continue;
                }
                if (!$filterByValue) {
                    $item['field_value'] = $value;
                }
            }
            $items[] = $item;
        }
        return OperationResult::success(['items' => $items, 'next_after_id' => $next]);
    }

    public function createEntity(string $entityType, array $payload): OperationResult {
        return $this->saveEntity($entityType, null, $payload);
    }

    public function updateEntity(string $entityType, int $entityId, array $payload, ?string $ifMatch = null): OperationResult {
        if ($entityId <= 0) {
            return OperationResult::validation('Invalid entity ID.');
        }
        return $this->saveEntity($entityType, $entityId, $payload, $ifMatch);
    }

    private function saveEntity(string $entityType, ?int $entityId, array $payload, ?string $ifMatch = null): OperationResult {
        $entityType = $this->normalizeEntityType($entityType);
        if ($entityType === '') {
            return OperationResult::validation('Unsupported entity type.');
        }

        $db = SafeMySQL::gi();
        $nested = (bool) $db->getOne('SELECT @@session.in_transaction');
        if ($ifMatch !== null) {
            if ($nested) {
                // A caller's existing repeatable-read snapshot can predate our owner lock.
                return OperationResult::failure('Start the conditional update outside an existing transaction.', 'conditional_transaction_active');
            }
            // Lock current reads of the full representation, including definitions and property values.
            $db->query('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        }
        $savepoint = uniqid('ee_content_');
        if ($nested) {
            $db->query('SAVEPOINT ?n', $savepoint);
        } else {
            $db->query('START TRANSACTION');
        }
        $finished = false;
        try {
            $result = $this->writeEntity($entityType, $entityId, $payload, $ifMatch);
            if ($result->isSuccess()) {
                if ($nested) {
                    $db->query('RELEASE SAVEPOINT ?n', $savepoint);
                } else {
                    $db->query('COMMIT');
                }
                $finished = true;
            }
            return $result;
        } catch (\Throwable $e) {
            Logger::error('content_api', 'Entity write failed.', ['entity_type' => $entityType, 'entity_id' => $entityId, 'exception' => $e]);
            return OperationResult::failure('Failed to save entity.', 'entity_save_failed');
        } finally {
            if (!$finished) {
                if ($nested) {
                    $db->query('ROLLBACK TO SAVEPOINT ?n', $savepoint);
                    $db->query('RELEASE SAVEPOINT ?n', $savepoint);
                } else {
                    $db->query('ROLLBACK');
                }
            }
        }
    }

    private function writeEntity(string $entityType, ?int $entityId, array $payload, ?string $ifMatch): OperationResult {
        $entityPayload = $this->unwrapEntityPayload($payload, $entityType);
        $languageCode = $this->normalizeLanguageCode($payload['language_code'] ?? $entityPayload['language_code'] ?? '');
        if ($languageCode === null) {
            return OperationResult::validation('Unsupported content language.', ['field' => 'language_code']);
        }
        $properties = $payload['properties'] ?? $entityPayload['properties'] ?? [];
        if (!is_array($properties) || !array_is_list($properties)) {
            return OperationResult::validation('Properties must be a list.');
        }
        $entityPayload = SafeMySQL::gi()->filterArray($entityPayload, $this->writableFields($entityType));
        $writeCore = $entityId === null || $entityPayload !== [];
        $descriptionSupplied = isset($entityPayload['description']) && is_string($entityPayload['description']);
        $idKey = $entityType === 'page' ? 'page_id' : 'category_id';
        if ($entityId !== null) {
            $table = $entityType === 'page' ? Constants::PAGES_TABLE : Constants::CATEGORIES_TABLE;
            $current = SafeMySQL::gi()->getRow(
                'SELECT * FROM ?n WHERE ?n = ?i AND language_code = ?s FOR UPDATE',
                $table, $idKey, $entityId, $languageCode
            );
            if (!$current) {
                if ($ifMatch !== null) {
                    return ContentEntityTag::failed();
                }
                return OperationResult::failure('Entity not found.', 'entity_not_found', ['entity_type' => $entityType, 'entity_id' => $entityId, 'language_code' => $languageCode]);
            }
            if ($ifMatch !== null && trim($ifMatch, " \t") !== '*') {
                $snapshot = $this->readEntity($entityType, $entityId, $languageCode);
                if ($snapshot->isFailure() || !ContentEntityTag::matches($ifMatch, ContentEntityTag::forData($snapshot->getData()))) {
                    return ContentEntityTag::failed();
                }
            }
            $entityPayload = $writeCore ? $this->mergeFieldsForUpdate($entityType, $entityPayload, $current) : $current;
            $entityPayload[$idKey] = $entityId;
        }
        if ($writeCore && $entityType === 'page' && !empty($entityPayload['parent_page_id'])) {
            $parent = SafeMySQL::gi()->getRow('SELECT category_id, language_code FROM ?n WHERE page_id = ?i', Constants::PAGES_TABLE, (int) $entityPayload['parent_page_id']);
            if (!$parent) {
                return OperationResult::validation('Parent page not found.', ['parent_page_id' => $entityPayload['parent_page_id']]);
            }
            $entityPayload['category_id'] = (int) $parent['category_id'];
            $languageCode = (string) $parent['language_code'];
        }
        $entityPayload['language_code'] = $languageCode;
        $writes = [];
        if ($properties !== [] || $entityId === null) {
            $typeId = $this->resolveTypeId($entityType, $entityPayload, $languageCode);
            $definitions = $this->buildPropertiesPayload($entityType, $typeId, $languageCode);
            $prepared = $this->preparePropertyWrites($properties, $definitions, $entityId === null);
            if ($prepared->isFailure()) {
                return $prepared;
            }
            $writes = $prepared->getData();
        }

        $savedId = $entityId;
        if ($writeCore) {
            if ($descriptionSupplied) {
                $entityPayload['description'] = FileSystem::extractBase64Images($entityPayload['description']);
            }
            $result = $entityType === 'page'
                ? $this->modelPages->updatePageData($entityPayload, $languageCode)
                : $this->modelCategories->updateCategoryData($entityPayload, $languageCode);
            if ($result->isFailure()) {
                return $result;
            }
            $savedId = $result->getId();
            if ($savedId <= 0) {
                return OperationResult::failure('Saved entity ID is missing.', 'entity_save_missing_id');
            }
        }
        foreach ($writes as $write) {
            $result = $this->modelProperties->updatePropertiesValueEntities($write + ['entity_id' => $savedId, 'entity_type' => $entityType], $languageCode);
            if ($result->isFailure()) {
                return $result;
            }
        }
        return $this->readEntity($entityType, $savedId, $languageCode);
    }

    private function buildEntityPayload(string $entityType, array $entityData, string $languageCode): array {
        $idKey = $entityType === 'page' ? 'page_id' : 'category_id';
        $typeId = $this->resolveTypeId($entityType, $entityData, $languageCode);
        return [
            'entity_type' => $entityType,
            'language_code' => $languageCode,
            'entity' => $entityData,
            'properties' => $this->buildPropertiesPayload($entityType, $typeId, $languageCode, (int) $entityData[$idKey]),
        ];
    }

    private function buildPropertiesPayload(string $entityType, int $typeId, string $languageCode, int $entityId = 0): array {
        $setIds = $typeId > 0 ? $this->modelCategoriesTypes->getCategoriesTypeSetsData($typeId) : [];
        $properties = [];
        foreach ($setIds as $setId) {
            $setData = $this->modelProperties->getPropertySetData((int) $setId, $languageCode);
            foreach (($setData['properties'] ?? []) as $propertyId => $propertyRow) {
                if (!in_array($propertyRow['property_entity_type'] ?? '', [$entityType, 'all'], true)) {
                    continue;
                }
                $valueRow = $entityId > 0
                    ? $this->modelProperties->getPropertyValuesForEntity($entityId, $entityType, (int) $propertyId, (int) $setId, $languageCode)
                    : [];
                $fields = PropertyFieldContract::buildRuntimeFields(
                    $propertyRow['default_values'] ?? [],
                    $valueRow['fields'] ?? [],
                    $propertyRow['type_fields'] ?? [],
                    $propertyRow
                );

                $properties[] = [
                    'property_id' => (int) $propertyId,
                    'set_id' => (int) $setId,
                    'set_name' => (string) ($setData['name'] ?? ''),
                    'name' => (string) ($propertyRow['name'] ?? ''),
                    'type_id' => (int) ($propertyRow['type_id'] ?? 0),
                    'type_name' => (string) ($propertyRow['type_name'] ?? ''),
                    'description' => (string) ($propertyRow['description'] ?? ''),
                    'is_multiple' => (int) ($propertyRow['is_multiple'] ?? 0),
                    'is_required' => (int) ($propertyRow['is_required'] ?? 0),
                    'fields' => $fields,
                ];
            }
        }
        usort($properties, static fn(array $left, array $right): int =>
            ($left['set_id'] <=> $right['set_id']) ?: ($left['property_id'] <=> $right['property_id'])
        );
        if ($properties) {
            $sets = ContentModelKeys::forIds($languageCode, 'property_sets', array_unique(array_column($properties, 'set_id')));
            $keys = ContentModelKeys::forIds($languageCode, 'properties', array_unique(array_column($properties, 'property_id')));
            foreach ($properties as $i => $definition) {
                $properties[$i]['set_key'] = $sets[$definition['set_id']] ?? null;
                $properties[$i]['property_key'] = $keys[$definition['property_id']] ?? null;
            }
        }
        return $properties;
    }

    private function preparePropertyWrites(array $properties, array $definitions, bool $creating): OperationResult {
        $writes = [];
        $seen = [];
        foreach ($properties as $index => $item) {
            if (!is_array($item)) {
                return OperationResult::validation('Invalid property payload item.', ['index' => $index]);
            }
            $context = ['index' => $index];
            $resolved = $this->resolvePropertyAddress($item, $definitions, $context);
            if ($resolved->isFailure()) {
                return $resolved;
            }
            $fields = $item['fields'] ?? $item['property_values'] ?? null;
            if (is_string($fields)) {
                $fields = json_decode($fields, true);
            }
            if (!is_array($fields) || !$fields) {
                return OperationResult::validation('Property fields must be a non-empty array.', $context);
            }
            $definition = $resolved->getData();
            $context['property_id'] = $definition['property_id'];
            $context['set_id'] = $definition['set_id'];
            $address = $definition['set_id'] . ':' . $definition['property_id'];
            if (isset($seen[$address])) {
                return OperationResult::validation('Duplicate property in this set.', $context);
            }
            $seen[$address] = true;
            $validation = PropertyFieldContract::validateApiFields($fields, $definition['fields'], $creating, $context);
            if ($validation->isFailure()) {
                return $validation;
            }
            $writes[] = ['property_id' => $definition['property_id'], 'set_id' => $definition['set_id'], 'fields' => $fields];
        }
        if ($creating) {
            foreach ($definitions as $definition) {
                if (!isset($seen[$definition['set_id'] . ':' . $definition['property_id']])) {
                    $context = ['property_id' => $definition['property_id'], 'set_id' => $definition['set_id']];
                    $validation = PropertyFieldContract::validateApiFields([], $definition['fields'], true, $context);
                    if ($validation->isFailure()) {
                        return $validation;
                    }
                }
            }
        }
        return OperationResult::success($writes);
    }

    private function resolvePropertyAddress(array $item, array $definitions, array $context = []): OperationResult {
        $address = array_intersect_key($item, array_flip(['property_id', 'set_id', 'set_key', 'property_key', 'name']));
        if (!isset($address['property_id']) && !isset($address['property_key']) && !isset($address['name'])) {
            return OperationResult::validation('A property ID, key or name is required.', $context);
        }
        $matches = $definitions;
        foreach ($address as $field => $value) {
            if (str_ends_with($field, '_id')) {
                $value = is_int($value) || is_string($value)
                    ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                    : false;
                if ($value === false) {
                    return OperationResult::validation('Property IDs must be positive integers.', $context + ['field' => $field]);
                }
            } elseif (!is_string($value) || trim($value) === '') {
                return OperationResult::validation('Property keys and names must be nonempty strings.', $context + ['field' => $field]);
            }
            $matches = array_filter($matches, static fn($row) => $field === 'name'
                ? mb_strtolower($row['name']) === mb_strtolower(trim($value))
                : ($row[$field] ?? null) === $value);
        }
        if (!$matches) {
            return OperationResult::validation('The supplied identifiers do not match an assigned property.', $context + $address);
        }
        if (count($matches) !== 1) {
            return OperationResult::failure('Ambiguous property reference. Specify the set and property.', 'ambiguous_property', $context + $address);
        }
        return OperationResult::success(reset($matches));
    }

    private function getContextType(string $entityType, array $context, string $languageCode): OperationResult {
        $typeId = $this->resolveTypeId($entityType, $context, $languageCode);
        if ($typeId <= 0 || !$this->modelCategoriesTypes->getCategoriesTypeData($typeId, $languageCode)) {
            return OperationResult::failure('Schema context not found for this language.', 'schema_context_not_found', $context + ['language_code' => $languageCode]);
        }
        return OperationResult::success(['type_id' => $typeId]);
    }

    private function resolveTypeId(string $entityType, array $context, string $languageCode): int {
        if ($entityType === 'page') {
            return (int) $this->modelCategories->getCategoryTypeId((int) ($context['category_id'] ?? 0), $languageCode);
        }
        return (int) ($context['type_id'] ?? 0);
    }

    private function loadEntityRow(string $entityType, int $entityId, string $languageCode): ?array {
        if ($entityId <= 0) {
            return null;
        }

        $row = $entityType === 'page'
            ? $this->modelPages->getPageData($entityId, $languageCode)
            : $this->modelCategories->getCategoryData($entityId, $languageCode);

        return is_array($row) ? $row : null;
    }

    private function writableFields(string $entityType): array {
        $contextFields = $entityType === 'page' ? ['parent_page_id', 'category_id'] : ['parent_id', 'type_id'];
        return array_merge($contextFields, ['title', 'status', 'slug', 'route_path', 'short_description', 'description',
            'search_enabled', 'search_scope_mask', 'search_scope_public', 'search_scope_manager', 'search_scope_admin']);
    }

    private function unwrapEntityPayload(array $payload, string $entityType): array {
        $entityKey = $entityType === 'page' ? 'page' : 'category';
        if (isset($payload[$entityKey]) && is_array($payload[$entityKey])) {
            return array_merge($payload, $payload[$entityKey]);
        }
        if (isset($payload['entity']) && is_array($payload['entity'])) {
            return array_merge($payload, $payload['entity']);
        }

        return $payload;
    }

    private function mergeFieldsForUpdate(string $entityType, array $entityPayload, array $currentEntity): array {
        $fallbackKeys = $entityType === 'page'
            ? ['category_id', 'parent_page_id', 'title', 'status']
            : ['type_id', 'title', 'description', 'parent_id', 'status'];

        foreach ($fallbackKeys as $key) {
            if (!array_key_exists($key, $entityPayload) && array_key_exists($key, $currentEntity)) {
                $entityPayload[$key] = $currentEntity[$key];
            }
        }

        $scopes = ['search_scope_public' => Constants::SEARCH_SCOPE_PUBLIC, 'search_scope_manager' => Constants::SEARCH_SCOPE_MANAGER,
            'search_scope_admin' => Constants::SEARCH_SCOPE_ADMIN];
        $changedScopes = array_intersect_key($entityPayload, $scopes);
        if (array_key_exists('search_enabled', $entityPayload) || array_key_exists('search_scope_mask', $entityPayload) || $changedScopes !== []) {
            $entityPayload['search_enabled'] ??= $currentEntity['search_enabled'];
            if (!array_key_exists('search_scope_mask', $entityPayload)) {
                $mask = (int) $currentEntity['search_scope_mask'];
                foreach ($changedScopes as $key => $enabled) {
                    $mask = filter_var($enabled, FILTER_VALIDATE_BOOLEAN) ? ($mask | $scopes[$key]) : ($mask & ~$scopes[$key]);
                }
                $entityPayload['search_scope_mask'] = $mask;
            }
        }
        return $entityPayload;
    }

    private function normalizeLanguageCode(mixed $languageCode): ?string {
        if (!is_string($languageCode)) {
            return null;
        }
        $code = strtoupper(trim($languageCode));
        if ($code === '') {
            return ee_get_default_content_lang_code();
        }
        return in_array($code, ee_get_content_lang_codes(), true) ? $code : null;
    }

    private function normalizeEntityType(string $entityType): string {
        $entityType = strtolower(trim($entityType));
        return in_array($entityType, ['page', 'category'], true) ? $entityType : '';
    }
}
