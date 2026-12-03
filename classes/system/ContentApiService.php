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
        $context = [$contextKey => $contextId];
        $typeId = $this->resolveTypeId($entityType, $context, $languageCode);
        if ($typeId <= 0 || !$this->modelCategoriesTypes->getCategoriesTypeData($typeId, $languageCode)) {
            return OperationResult::failure('Schema context not found for this language.', 'schema_context_not_found', $context + ['language_code' => $languageCode]);
        }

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

    public function createEntity(string $entityType, array $payload): OperationResult {
        return $this->saveEntity($entityType, null, $payload);
    }

    public function updateEntity(string $entityType, int $entityId, array $payload): OperationResult {
        if ($entityId <= 0) {
            return OperationResult::validation('Invalid entity ID.');
        }
        return $this->saveEntity($entityType, $entityId, $payload);
    }

    private function saveEntity(string $entityType, ?int $entityId, array $payload): OperationResult {
        $entityType = $this->normalizeEntityType($entityType);
        if ($entityType === '') {
            return OperationResult::validation('Unsupported entity type.');
        }

        $db = SafeMySQL::gi();
        $nested = (bool) $db->getOne('SELECT @@session.in_transaction');
        $savepoint = uniqid('ee_content_');
        if ($nested) {
            $db->query('SAVEPOINT ?n', $savepoint);
        } else {
            $db->query('START TRANSACTION');
        }
        $finished = false;
        try {
            $result = $this->writeEntity($entityType, $entityId, $payload);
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

    private function writeEntity(string $entityType, ?int $entityId, array $payload): OperationResult {
        $entityPayload = $this->unwrapEntityPayload($payload, $entityType);
        $languageCode = $this->normalizeLanguageCode((string) ($payload['language_code'] ?? $entityPayload['language_code'] ?? ''));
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
                return OperationResult::failure('Entity not found.', 'entity_not_found', ['entity_type' => $entityType, 'entity_id' => $entityId, 'language_code' => $languageCode]);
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
        return $this->getEntity($entityType, $savedId, $languageCode);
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
        return $properties;
    }

    private function preparePropertyWrites(array $properties, array $definitions, bool $creating): OperationResult {
        $lookup = [];
        foreach ($definitions as $row) {
            $lookup['id:' . $row['property_id']][] = $row;
            $lookup['name:' . mb_strtolower($row['name'])][] = $row;
        }

        $writes = [];
        $seen = [];
        foreach ($properties as $index => $item) {
            if (!is_array($item)) {
                return OperationResult::validation('Invalid property payload item.', ['index' => $index]);
            }
            if (isset($item['property_id']) && filter_var($item['property_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                return OperationResult::validation('property_id must be a positive integer.', ['index' => $index]);
            }
            if (isset($item['name']) && !is_string($item['name'])) {
                return OperationResult::validation('Property name must be a string.', ['index' => $index]);
            }
            $propertyId = (int) ($item['property_id'] ?? 0);
            $name = trim($item['name'] ?? '');
            $key = $propertyId > 0 ? 'id:' . $propertyId : 'name:' . mb_strtolower($name);
            $matches = $lookup[$key] ?? [];
            if (array_key_exists('set_id', $item)) {
                $setId = filter_var($item['set_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $matches = array_values(array_filter($matches, static fn(array $row): bool => $row['set_id'] === $setId));
            }
            $context = ['index' => $index, 'property_id' => $propertyId, 'name' => $name, 'set_id' => $item['set_id'] ?? null];
            if (!$matches) {
                return OperationResult::validation('Property definition is not assigned to the entity in this context.', $context);
            }
            if (count($matches) !== 1) {
                return OperationResult::failure('Ambiguous property reference. Specify property_id and set_id.', 'ambiguous_property', $context);
            }
            $fields = $item['fields'] ?? $item['property_values'] ?? null;
            if (is_string($fields)) {
                $fields = json_decode($fields, true);
            }
            if (!is_array($fields) || !$fields) {
                return OperationResult::validation('Property fields must be a non-empty array.', $context);
            }
            $definition = $matches[0];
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

    private function normalizeLanguageCode(string $languageCode): string {
        return ee_get_default_content_lang_code(strtoupper(trim($languageCode)));
    }

    private function normalizeEntityType(string $entityType): string {
        $entityType = strtolower(trim($entityType));
        return in_array($entityType, ['page', 'category'], true) ? $entityType : '';
    }
}
