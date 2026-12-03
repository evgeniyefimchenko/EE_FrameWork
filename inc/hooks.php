<?php
// @ee-align 257 | @ee-flow 11>3>8

/**
 * Евгений Ефимченко, efimchenko.com
 * Реализует обработчики хуков
 * /inc/hooks.php
 */
use classes\system\SysClass;
use classes\system\Hook;
use classes\helpers\ClassSearchEngine;
use classes\helpers\FilterService;
use classes\system\ErrorLogger;
use classes\system\Constants;
use classes\system\PropertyFieldContract;
use classes\system\View;
use classes\system\CacheManager;
use classes\plugins\SafeMySQL;

// === Регистрация хуков ===

if (!function_exists('ee_add_core_hook')) {
    function ee_add_core_hook(string $key, $callback, int $priority = 10): bool {
        return Hook::add($key, $callback, $priority, 'core', 'core');
    }
}

if (!function_exists('ee_is_bulk_import_mode')) {
    function ee_is_bulk_import_mode(): bool {
        return defined('ENV_BULK_IMPORT_MODE') && (bool) ENV_BULK_IMPORT_MODE;
    }
}

if (!function_exists('ee_finish_http_response')) {
    /**
     * По возможности завершает HTTP-ответ до запуска тяжёлых shutdown-задач.
     * Для CLI/cron ничего не делает, чтобы фоновые сценарии отрабатывали как обычно.
     */
    function ee_finish_http_response(): void {
        static $finished = false;

        if ($finished) {
            return;
        }

        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return;
        }

        $finished = true;

        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        ignore_user_abort(true);

        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
            return;
        }

        while (ob_get_level() > 0) {
            @ob_end_flush();
        }

        @flush();
    }
}

if (!function_exists('ee_hook_before_snapshot')) {
    /**
     * Возвращает снапшот старых данных, если модель положила его в hook-payload.
     */
    function ee_hook_before_snapshot(array $payload): array {
        $before = $payload['_hook_before'] ?? null;
        return is_array($before) ? $before : [];
    }
}

if (!function_exists('ee_hook_normalize_compare_value')) {
    /**
     * Нормализует значения для безопасного сравнения old/new без ложных срабатываний.
     */
    function ee_hook_normalize_compare_value(mixed $value): string {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) ? $encoded : '';
    }
}

if (!function_exists('ee_hook_field_changed')) {
    function ee_hook_field_changed(array $payload, string $field): bool {
        $before = ee_hook_before_snapshot($payload);
        if ($before === []) {
            return true;
        }

        $afterValue = array_key_exists($field, $payload)
            ? $payload[$field]
            : ($before[$field] ?? null);

        return ee_hook_normalize_compare_value($before[$field] ?? null)
            !== ee_hook_normalize_compare_value($afterValue);
    }
}

if (!function_exists('ee_hook_any_field_changed')) {
    /**
     * true = либо insert/без снапшота, либо реально изменилось хотя бы одно из полей.
     *
     * @param array<int, string> $fields
     */
    function ee_hook_any_field_changed(array $payload, array $fields): bool {
        $before = ee_hook_before_snapshot($payload);
        if ($before === []) {
            return true;
        }

        foreach ($fields as $field) {
            if (ee_hook_field_changed($payload, (string) $field)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('ee_property_hook_definition')) {
    /**
     * Возвращает описание свойства, нужное для решения: влияет ли оно на search/filters.
     */
    function ee_property_hook_definition(int $propertyId, string $languageCode = ENV_DEF_LANG): ?array {
        static $cache = [];

        $propertyId = (int) $propertyId;
        $languageCode = strtoupper(trim($languageCode)) ?: strtoupper((string) ENV_DEF_LANG);
        if ($propertyId <= 0) {
            return null;
        }

        $cacheKey = $propertyId . '|' . $languageCode;
        if (!array_key_exists($cacheKey, $cache)) {
            $cache[$cacheKey] = SafeMySQL::gi()->getRow(
                'SELECT p.property_id, p.language_code, p.entity_type, p.search_enabled_default, p.default_values,
                        p.is_multiple, p.is_required, p.status, pt.fields AS type_fields
                 FROM ?n AS p
                 LEFT JOIN ?n AS pt
                   ON pt.type_id = p.type_id
                  AND pt.language_code = p.language_code
                 WHERE p.property_id = ?i
                   AND p.language_code = ?s
                 LIMIT 1',
                Constants::PROPERTIES_TABLE,
                Constants::PROPERTY_TYPES_TABLE,
                $propertyId,
                $languageCode
            ) ?: null;
        }

        return is_array($cache[$cacheKey]) ? $cache[$cacheKey] : null;
    }
}

if (!function_exists('ee_property_hook_schema_fields')) {
    /**
     * Возвращает нормализованную схему полей свойства без привязки к конкретному значению.
     *
     * @return array<int, array<string, mixed>>
     */
    function ee_property_hook_schema_fields(array $propertyRow): array {
        static $cache = [];

        $propertyId = (int) ($propertyRow['property_id'] ?? 0);
        $languageCode = strtoupper(trim((string) ($propertyRow['language_code'] ?? ENV_DEF_LANG))) ?: strtoupper((string) ENV_DEF_LANG);
        $cacheKey = $propertyId . '|' . $languageCode;
        if (!array_key_exists($cacheKey, $cache)) {
            $cache[$cacheKey] = PropertyFieldContract::normalizeDefaultFieldsForStorage(
                $propertyRow['default_values'] ?? [],
                $propertyRow['type_fields'] ?? [],
                $propertyRow,
                $propertyRow['default_values'] ?? []
            );
        }

        return is_array($cache[$cacheKey]) ? $cache[$cacheKey] : [];
    }
}

if (!function_exists('ee_property_hook_affects_search')) {
    /**
     * true, если структура свойства вообще может попасть в поисковый индекс.
     */
    function ee_property_hook_affects_search(array $propertyRow): bool {
        if ((int) ($propertyRow['search_enabled_default'] ?? 1) !== 1) {
            return false;
        }

        static $searchableTypes = [
            'text',
            'number',
            'date',
            'date-range',
            'repeatable-group',
            'time',
            'datetime-local',
            'email',
            'phone',
            'textarea',
            'select',
            'checkbox',
            'radio',
        ];

        foreach (ee_property_hook_schema_fields($propertyRow) as $field) {
            $fieldType = strtolower(trim((string) ($field['type'] ?? '')));
            if (in_array($fieldType, $searchableTypes, true)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('ee_property_hook_affects_filters')) {
    /**
     * true, если структура свойства влияет на materialized-фильтры категорий.
     */
    function ee_property_hook_affects_filters(array $propertyRow): bool {
        static $filterTypes = ['select', 'checkbox', 'radio', 'number', 'date', 'time', 'datetime-local'];

        foreach (ee_property_hook_schema_fields($propertyRow) as $field) {
            $fieldType = strtolower(trim((string) ($field['type'] ?? '')));
            if (in_array($fieldType, $filterTypes, true)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('ee_page_hook_context')) {
    /**
     * Возвращает только тот контекст страницы, который нужен property-hooks.
     */
    function ee_page_hook_context(int $pageId): ?array {
        static $cache = [];

        $pageId = (int) $pageId;
        if ($pageId <= 0) {
            return null;
        }

        if (!array_key_exists($pageId, $cache)) {
            $cache[$pageId] = SafeMySQL::gi()->getRow(
                'SELECT category_id, language_code, status
                 FROM ?n
                 WHERE page_id = ?i
                 LIMIT 1',
                Constants::PAGES_TABLE,
                $pageId
            ) ?: null;
        }

        return is_array($cache[$pageId]) ? $cache[$pageId] : null;
    }
}

/**
 * Вызывается перед получением стандартных представлений в контроллере
 * @param View $view Объект представления
 */
ee_add_core_hook('A_beforeGetStandardViews', 'beforeGetStandardViewsHandler');

/**
 * Вызывается ПОСЛЕ обновления/создания данных категории в ModelCategories::updateCategoryData
 * @param int $categoryId ID созданной или обновлённой категории
 * @param array $categoryData Массив данных, переданных в updateCategoryData (может содержать ключ 'oldCategoryType' при смене типа)
 * @param string $method Метод ('insert' или 'update')
 */
ee_add_core_hook('afterUpdateCategoryData', 'afterUpdateCategoryDataHandler'); // Для синхронизации свойств при смене типа
ee_add_core_hook('afterUpdateCategoryData', 'createSearchIndexCategory'); // Для поисковой индексации
ee_add_core_hook('afterUpdateCategoryData', 'afterUpdateCategoryFiltersHandler'); // Для пересчета materialized-фильтров
ee_add_core_hook('afterUpdateCategoryData', 'afterUpdateCategoryCacheHandler', 50);

/**
 * Вызывается ПОСЛЕ удаления категории (предполагается из ModelCategories::deleteCategory)
 * @param int $categoryId ID удаляемой категории
 * @param mixed $categoryData Дополнительные данные (могут быть null или отсутствовать)
 * @param string $method Метод ('delete')
 */
ee_add_core_hook('afterDeleteCategory', 'deleteSearchIndexCategory');
ee_add_core_hook('afterDeleteCategory', 'deleteCategoryFiltersHandler');
ee_add_core_hook('afterDeleteCategory', 'clearPublicHtmlCacheAfterContentMutation', 50);

/**
 * Вызывается ПОСЛЕ обновления/создания данных страницы в ModelPages::updatePageData
 * @param int $pageId ID созданной или обновлённой страницы
 * @param array $pageData Массив данных, переданных в updatePageData
 * @param string $method Метод ('insert' или 'update')
 */
ee_add_core_hook('afterUpdatePageData', 'createSearchIndexPage');
ee_add_core_hook('afterUpdatePageData', 'afterUpdatePageDataHandler'); // Для синхронизации свойств при смене категории страницы
ee_add_core_hook('afterUpdatePageData', 'afterUpdatePageFiltersHandler'); // Для пересчета materialized-фильтров
ee_add_core_hook('afterUpdatePageData', 'afterUpdatePageCacheHandler', 50);

/**
 * Вызывается ПОСЛЕ удаления страницы (предполагается из ModelPages::deletePage)
 * @param int $pageId ID удаляемой страницы
 * @param mixed $pageData Дополнительные данные (могут быть null или отсутствовать)
 * @param string $method Метод ('delete')
 */
ee_add_core_hook('afterDeletePage', 'deleteSearchIndexPage');
ee_add_core_hook('afterDeletePage', 'deletePageFiltersHandler');
ee_add_core_hook('afterDeletePage', 'clearPublicHtmlCacheAfterContentMutation', 50);

/**
 * Вызывается ПОСЛЕ обновления связи между типами категориями и наборами свойств
 * @param int $typeId Переданный тип для обновления
 * @param array $setIds Идентификаторы наборов свойств для связывания с указанным типом категории
 * @param array $allTypeIds Все IDs включая переданный тип и его потомков
 */
ee_add_core_hook('postUpdateCategoriesTypeSetsData', 'updateCategoriesTypeSetsHandler');
ee_add_core_hook('postUpdateCategoriesTypeSetsData', 'clearPublicHtmlCacheAfterContentMutation', 50);

/**
 * Вызывается ПОСЛЕ обновления или добавления значения свойства для сущностей
 * @param int $valueId ID записи значения свойства в Constants::PROPERTY_VALUES_TABLE
 * @param array $propertyData Набор данных свойства (включая entity_type, entity_id)
 * @param string $action Выполненное действие ('update' или 'insert')
 */
ee_add_core_hook('postUpdatePropertiesValueEntities', 'postUpdatePropertiesValueHandler');
ee_add_core_hook('postUpdatePropertiesValueEntities', 'clearPublicHtmlCacheAfterContentMutation', 50);

/**
 * Вызывается ПЕРЕД обновлением или добавлением значения свойства для сущностей
 * @param int $valueId ID записи значения свойства (0 для нового)
 * @param array $propertyData Набор данных свойства
 */
ee_add_core_hook('preUpdatePropertiesValueEntities', 'preUpdatePropertiesHandler');

/**
 * Регистрируем хук, который срабатывает после изменения
 * состава свойств в наборе
 * @param int   $setId              ID набора свойств, который был изменен
 * @param array $addedPropertyIds   Массив ID свойств, которые были ДОБАВЛЕНЫ в набор
 * @param array $deletedPropertyIds Массив ID свойств, которые были УДАЛЕНЫ из набора
 */
ee_add_core_hook('afterUpdatePropertySetComposition', 'syncEntitiesOnSetUpdate');
ee_add_core_hook('afterUpdatePropertySetComposition', 'clearPublicHtmlCacheAfterContentMutation', 50);
// Collect existing owners before obsolete values are deleted. The indexes read committed data at shutdown.
ee_add_core_hook('beforePropertyLifecycleRebuild', 'afterPropertyLifecycleRebuildFiltersHandler');
ee_add_core_hook('beforePropertyTypeLifecycleRebuild', 'afterPropertyTypeLifecycleRebuildFiltersHandler');
ee_add_core_hook('afterPropertySetLifecycleRebuild', 'clearPublicHtmlCacheAfterContentMutation', 50);
ee_add_core_hook('afterCategoryTypeLifecycleRebuild', 'clearPublicHtmlCacheAfterContentMutation', 50);
ee_add_core_hook('afterPropertyLifecycleRebuild', 'clearPublicHtmlCacheAfterContentMutation', 50);
ee_add_core_hook('afterPropertyTypeLifecycleRebuild', 'clearPublicHtmlCacheAfterContentMutation', 50);
ee_add_core_hook('afterUpdatePropertyData', 'afterUpdatePropertySearchHandler');
ee_add_core_hook('afterUpdatePropertyData', 'clearPublicHtmlCacheAfterContentMutation', 50);

// === Функции-обработчики ===

/**
 * Планирует переиндексацию сущности в конце request и дедуплицирует повторные записи.
 */
function scheduleSearchEntityReindex(string $entityType, int $entityId, ?string $languageCode = null): void {
    static $queue = [];
    static $shutdownRegistered = false;

    if (ee_is_bulk_import_mode()) {
        return;
    }

    $entityType = strtolower(trim($entityType));
    if ($entityId <= 0 || !in_array($entityType, ['page', 'category'], true)) {
        return;
    }

    $queueKey = $entityType . ':' . $entityId . ':' . ($languageCode ?? '');
    $queue[$queueKey] = [
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'language_code' => $languageCode,
    ];

    if ($shutdownRegistered) {
        return;
    }

    register_shutdown_function(static function () use (&$queue): void {
        if (empty($queue)) {
            return;
        }
        ee_finish_http_response();
        try {
            $searchEngine = new ClassSearchEngine();
            foreach ($queue as $task) {
                $searchEngine->reindexEntity(
                    (string) $task['entity_type'],
                    (int) $task['entity_id'],
                    isset($task['language_code']) ? (string) $task['language_code'] : null
                );
            }
        } catch (\Throwable $e) {
            new ErrorLogger('Hook error (scheduleSearchEntityReindex shutdown): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
                'queue' => $queue,
                'trace' => $e->getTraceAsString(),
            ]);
        } finally {
            $queue = [];
        }
    });

    $shutdownRegistered = true;
}

/**
 * Планирует каскадную переиндексацию категории, её подкатегорий и страниц внутри ветки.
 *
 * @param array<int>|int $categoryIds
 */
function scheduleSearchBranchReindex(array|int $categoryIds, ?string $languageCode = null): void {
    static $queue = [];
    static $shutdownRegistered = false;

    if (ee_is_bulk_import_mode()) {
        return;
    }

    if (!is_array($categoryIds)) {
        $categoryIds = [$categoryIds];
    }

    $languageCode = is_string($languageCode) && trim($languageCode) !== '' ? trim($languageCode) : ENV_DEF_LANG;
    $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds), static fn(int $id): bool => $id > 0)));
    if ($categoryIds === []) {
        return;
    }

    foreach ($categoryIds as $categoryId) {
        $queue[$languageCode . ':' . $categoryId] = [
            'category_id' => $categoryId,
            'language_code' => $languageCode,
        ];
    }

    if ($shutdownRegistered) {
        return;
    }

    register_shutdown_function(static function () use (&$queue): void {
        if ($queue === []) {
            return;
        }

        ee_finish_http_response();
        try {
            $searchEngine = new ClassSearchEngine();
            $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
            $grouped = [];
            foreach ($queue as $task) {
                $lang = (string) ($task['language_code'] ?? ENV_DEF_LANG);
                $grouped[$lang][] = (int) ($task['category_id'] ?? 0);
            }

            foreach ($grouped as $lang => $rootCategoryIds) {
                $branchCategoryIds = [];
                foreach (array_values(array_unique(array_filter($rootCategoryIds))) as $rootCategoryId) {
                    if ($rootCategoryId <= 0) {
                        continue;
                    }
                    if ($objectModelCategories && method_exists($objectModelCategories, 'getCategoryDescendantsShort')) {
                        foreach ((array) $objectModelCategories->getCategoryDescendantsShort($rootCategoryId, $lang) as $row) {
                            $branchCategoryIds[] = (int) ($row['category_id'] ?? 0);
                        }
                    } else {
                        $branchCategoryIds[] = $rootCategoryId;
                    }
                }

                $branchCategoryIds = array_values(array_unique(array_filter($branchCategoryIds, static fn(int $id): bool => $id > 0)));
                if ($branchCategoryIds === []) {
                    continue;
                }

                foreach ($branchCategoryIds as $categoryId) {
                    $searchEngine->reindexEntity('category', $categoryId, $lang);
                }

                $pageIds = SafeMySQL::gi()->getCol(
                    'SELECT page_id FROM ?n WHERE category_id IN (?a) AND language_code = ?s',
                    Constants::PAGES_TABLE,
                    $branchCategoryIds,
                    $lang
                );
                foreach (array_values(array_unique(array_filter(array_map('intval', (array) $pageIds), static fn(int $id): bool => $id > 0))) as $pageId) {
                    $searchEngine->reindexEntity('page', $pageId, $lang);
                }
            }
        } catch (\Throwable $e) {
            new ErrorLogger('Hook error (scheduleSearchBranchReindex shutdown): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
                'queue' => $queue,
                'trace' => $e->getTraceAsString(),
            ]);
        } finally {
            $queue = [];
        }
    });

    $shutdownRegistered = true;
}

/**
 * Планирует каскадную переиндексацию веток категорий с автоматическим определением языка.
 *
 * @param array<int>|int $categoryIds
 */
function scheduleSearchBranchReindexResolved(array|int $categoryIds): void {
    if (!is_array($categoryIds)) {
        $categoryIds = [$categoryIds];
    }

    $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds), static fn(int $id): bool => $id > 0)));
    if ($categoryIds === []) {
        return;
    }

    $rows = SafeMySQL::gi()->getAll(
        'SELECT category_id, language_code FROM ?n WHERE category_id IN (?a)',
        Constants::CATEGORIES_TABLE,
        $categoryIds
    );

    if ($rows === []) {
        return;
    }

    $grouped = [];
    foreach ($rows as $row) {
        $categoryId = (int) ($row['category_id'] ?? 0);
        $languageCode = trim((string) ($row['language_code'] ?? ENV_DEF_LANG));
        if ($categoryId <= 0 || $languageCode === '') {
            continue;
        }
        $grouped[$languageCode][] = $categoryId;
    }

    foreach ($grouped as $languageCode => $resolvedCategoryIds) {
        scheduleSearchBranchReindex($resolvedCategoryIds, $languageCode);
    }
}

/**
 * Планирует пересчёт category-фильтров в конце request и расширяет список ancestors.
 *
 * @param array<int>|int $categoryIds
 */
function scheduleCategoryFiltersRefresh(array|int $categoryIds, ?string $languageCode = null): void {
    static $queue = [];
    static $shutdownRegistered = false;

    if (ee_is_bulk_import_mode()) {
        return;
    }

    if (!is_array($categoryIds)) {
        $categoryIds = [$categoryIds];
    }
    $languageCode = is_string($languageCode) && trim($languageCode) !== '' ? trim($languageCode) : ENV_DEF_LANG;
    $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds), static fn(int $id): bool => $id > 0)));
    if ($categoryIds === []) {
        return;
    }

    try {
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        if ($objectModelCategories && method_exists($objectModelCategories, 'getCategoryAncestorIds')) {
            $expanded = [];
            foreach ($categoryIds as $categoryId) {
                $expanded = array_merge($expanded, $objectModelCategories->getCategoryAncestorIds($categoryId, $languageCode, true));
            }
            $categoryIds = array_values(array_unique(array_filter(array_map('intval', $expanded), static fn(int $id): bool => $id > 0)));
        }
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (scheduleCategoryFiltersRefresh expand): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'category_ids' => $categoryIds,
            'language_code' => $languageCode,
            'trace' => $e->getTraceAsString(),
        ]);
    }

    foreach ($categoryIds as $categoryId) {
        $queue[$languageCode . ':' . $categoryId] = [
            'category_id' => $categoryId,
            'language_code' => $languageCode,
        ];
    }

    if ($shutdownRegistered) {
        return;
    }

    register_shutdown_function(static function () use (&$queue): void {
        if ($queue === []) {
            return;
        }

        ee_finish_http_response();
        try {
            $service = new FilterService();
            $grouped = [];
            foreach ($queue as $task) {
                $lang = (string) ($task['language_code'] ?? ENV_DEF_LANG);
                $grouped[$lang][] = (int) ($task['category_id'] ?? 0);
            }
            foreach ($grouped as $lang => $categoryIds) {
                $service->regenerateFiltersForCategories($categoryIds, $lang);
            }
        } catch (\Throwable $e) {
            new ErrorLogger('Hook error (scheduleCategoryFiltersRefresh shutdown): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
                'queue' => $queue,
                'trace' => $e->getTraceAsString(),
            ]);
        } finally {
            $queue = [];
        }
    });

    $shutdownRegistered = true;
}

/**
 * Планирует единственную очистку публичного HTML cache в конце request.
 */
function schedulePublicHtmlCacheClear(string $reason = 'content_mutation', array $context = []): void {
    static $scheduled = false;
    static $reasons = [];

    if (ee_is_bulk_import_mode()) {
        return;
    }

    $reasons[] = [
        'reason' => $reason,
        'context' => $context,
    ];

    if ($scheduled) {
        return;
    }

    register_shutdown_function(static function () use (&$reasons): void {
        ee_finish_http_response();
        try {
            CacheManager::clearHtmlCache();
        } catch (\Throwable $e) {
            new ErrorLogger('Hook error (schedulePublicHtmlCacheClear shutdown): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
                'reasons' => $reasons,
                'trace' => $e->getTraceAsString(),
            ]);
        } finally {
            $reasons = [];
        }
    });

    $scheduled = true;
}

/**
 * Универсальный hook handler для инвалидации публичного HTML cache.
 */
function clearPublicHtmlCacheAfterContentMutation(...$args): void {
    schedulePublicHtmlCacheClear(__FUNCTION__, ['args' => $args]);
}

/**
 * Резолвит язык категорий по БД и планирует refresh по языковым группам.
 *
 * @param array<int>|int $categoryIds
 */
function scheduleCategoryFiltersRefreshResolved(array|int $categoryIds): void {
    if (!is_array($categoryIds)) {
        $categoryIds = [$categoryIds];
    }
    $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds), static fn(int $id): bool => $id > 0)));
    if ($categoryIds === []) {
        return;
    }

    $rows = SafeMySQL::gi()->getAll(
        'SELECT category_id, language_code FROM ?n WHERE category_id IN (?a)',
        Constants::CATEGORIES_TABLE,
        $categoryIds
    );
    if ($rows === []) {
        return;
    }

    $grouped = [];
    foreach ($rows as $row) {
        $categoryId = (int) ($row['category_id'] ?? 0);
        $languageCode = trim((string) ($row['language_code'] ?? ENV_DEF_LANG));
        if ($categoryId <= 0 || $languageCode === '') {
            continue;
        }
        $grouped[$languageCode][] = $categoryId;
    }

    foreach ($grouped as $languageCode => $resolvedCategoryIds) {
        scheduleCategoryFiltersRefresh($resolvedCategoryIds, $languageCode);
    }
}

/**
 * Находит все категории, на которые влияют указанные свойства.
 *
 * @param array<int> $propertyIds
 * @return array<int>
 */
function getAffectedCategoryIdsByPropertyIds(array $propertyIds): array {
    $propertyIds = array_values(array_unique(array_filter(array_map('intval', $propertyIds), static fn(int $id): bool => $id > 0)));
    if ($propertyIds === []) {
        return [];
    }

    $categoryIds = SafeMySQL::gi()->getCol(
        "SELECT DISTINCT entity_id
         FROM ?n
         WHERE property_id IN (?a)
           AND entity_type = 'category'",
        Constants::PROPERTY_VALUES_TABLE,
        $propertyIds
    );
    $pageCategoryIds = SafeMySQL::gi()->getCol(
        "SELECT DISTINCT pg.category_id
         FROM ?n AS pv
         INNER JOIN ?n AS pg
            ON pg.page_id = pv.entity_id
           AND pg.language_code = pv.language_code
         WHERE pv.property_id IN (?a)
           AND pv.entity_type = 'page'",
        Constants::PROPERTY_VALUES_TABLE,
        Constants::PAGES_TABLE,
        $propertyIds
    );

    return array_values(array_unique(array_filter(array_map(
        'intval',
        array_merge($categoryIds, $pageCategoryIds)
    ), static fn(int $id): bool => $id > 0)));
}

/**
 * Синхронизирует сущности после изменения состава набора свойств
 * @param int   $setId                ID измененного набора
 * @param array $addedPropertyIds     ID добавленных свойств
 * @param array $deletedPropertyIds   ID удаленных свойств
 */
function syncEntitiesOnSetUpdate(int $setId, array $addedPropertyIds, array $deletedPropertyIds, bool $alreadyDispatched = false): void {
    if ($alreadyDispatched) {
        return;
    }
    try {
        $propertyLifecycle = SysClass::getModelObject('admin', 'm_property_lifecycle');
        if ($propertyLifecycle) {
            $sync = $propertyLifecycle->dispatchPropertySetSync($setId, $addedPropertyIds, $deletedPropertyIds);
            if (empty($sync['success'])) {
                throw new RuntimeException(implode(', ', $sync['errors'] ?? ['property_set_sync_failed']));
            }
            return;
        }
        $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
        if (!$objectModelCategoriesTypes || !$objectModelCategories || !$objectModelProperties) {
            throw new \Exception('Не удалось получить одну из моделей в syncEntitiesOnSetUpdate');
        }
        $typeIds = $objectModelCategoriesTypes->getCategoryTypeIdsBySet($setId);
        if (empty($typeIds)) {
            return;
        }
        $allRequiredSetIds = $objectModelCategoriesTypes->getCategoriesTypeSetsData($typeIds);
        $allCategoriesIds = [];
        foreach (SafeMySQL::gi()->getAll(
            'SELECT category_id FROM ?n WHERE type_id IN (?a)',
            Constants::CATEGORIES_TABLE,
            $typeIds
        ) as $categoryRow) {
            $allCategoriesIds[] = (int) ($categoryRow['category_id'] ?? 0);
        }
        $allCategoriesIds = array_values(array_unique(array_filter($allCategoriesIds, static fn(int $id): bool => $id > 0)));
        if ($allCategoriesIds === []) {
            return;
        }
        $allPages = SafeMySQL::gi()->getAll(
            'SELECT page_id FROM ?n WHERE category_id IN (?a)',
            Constants::PAGES_TABLE,
            $allCategoriesIds
        );
        $objects = [
            'objectModelProperties' => $objectModelProperties,
            'objectModelCategoriesTypes' => $objectModelCategoriesTypes,
            'objectModelCategories' => $objectModelCategories
        ];
        updatePropertiesForAnEntity(
                $allCategoriesIds,
                $allPages,
                $allRequiredSetIds,
                $objects,
                $setId,
                $addedPropertyIds,
                $deletedPropertyIds
        );
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (syncEntitiesOnSetUpdate): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'setId' => $setId,
            'addedPropertyIds' => $addedPropertyIds,
            'deletedPropertyIds' => $deletedPropertyIds,
            'trace' => $e->getTraceAsString(),
        ]);
        throw $e;
    }
}

/**
 * Обработчик хука перед получением стандартных представлений
 */
function beforeGetStandardViewsHandler(View $view): void {
    return;
}

/**
 * Обработчик хука для обновления связей свойств при смене типа категории или набора свойств
 */
function updateCategoriesTypeSetsHandler(int $typeId, array $setIds, array $allTypeIds): void {
    try {
        $propertyLifecycle = SysClass::getModelObject('admin', 'm_property_lifecycle');
        if ($propertyLifecycle) {
            $sync = $propertyLifecycle->dispatchCategoryTypeSync($typeId, $setIds, $allTypeIds);
            if (($sync['success'] ?? true) === false || !empty($sync['errors'])) {
                throw new \RuntimeException('Category type lifecycle failed: ' . json_encode($sync['errors'] ?? []));
            }
            return;
        }
        $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
        if (!$objectModelCategoriesTypes || !$objectModelCategories || !$objectModelProperties) {
            throw new \Exception('Не удалось получить одну из моделей в updateCategoriesTypeSetsHandler');
        }
        $allCategoriesIds = [];
        foreach (SafeMySQL::gi()->getAll(
            'SELECT category_id FROM ?n WHERE type_id IN (?a)',
            Constants::CATEGORIES_TABLE,
            $allTypeIds
        ) as $categoryRow) {
            $allCategoriesIds[] = (int) ($categoryRow['category_id'] ?? 0);
        }
        $allCategoriesIds = array_values(array_unique(array_filter($allCategoriesIds, static fn(int $id): bool => $id > 0)));
        if ($allCategoriesIds === []) {
            return;
        }
        // Берем актуальные наборы напрямую из БД после обновления связей типов.
        $allCategoriesSetIds = $objectModelCategoriesTypes->getCategoriesTypeSetsData($allTypeIds);
        $allPages = SafeMySQL::gi()->getAll(
            'SELECT page_id FROM ?n WHERE category_id IN (?a)',
            Constants::PAGES_TABLE,
            $allCategoriesIds
        );
        $objects['objectModelProperties'] = $objectModelProperties;
        $objects['objectModelCategoriesTypes'] = $objectModelCategoriesTypes;
        $objects['objectModelCategories'] = $objectModelCategories;
        updatePropertiesForAnEntity($allCategoriesIds, $allPages, $allCategoriesSetIds, $objects);
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (updateCategoriesTypeSetsHandler): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'typeId' => $typeId, 'setIds' => $setIds, 'allTypeIds' => $allTypeIds, 'trace' => $e->getTraceAsString()
        ]);
        throw $e;
    }
}

/**
 * Обработчик хука ПОСЛЕ обновления значения свойства
 */
function postUpdatePropertiesValueHandler(int $valueId, array $propertyData, string $action): void {
    $entityType = strtolower(trim((string) ($propertyData['entity_type'] ?? '')));
    $entityId = (int) ($propertyData['entity_id'] ?? 0);
    if ($entityId <= 0 || !in_array($entityType, ['page', 'category'], true)) {
        return;
    }

    $propertyId = (int) ($propertyData['property_id'] ?? 0);
    if ($propertyId <= 0) {
        return;
    }

    $languageCode = strtoupper(trim((string) ($propertyData['language_code'] ?? ENV_DEF_LANG))) ?: strtoupper((string) ENV_DEF_LANG);
    $propertyRow = ee_property_hook_definition($propertyId, $languageCode);
    if ($propertyRow === null || strtolower(trim((string) ($propertyRow['status'] ?? 'active'))) !== 'active') {
        return;
    }

    $shouldReindexSearch = ee_property_hook_affects_search($propertyRow);
    $shouldRefreshFilters = $entityType === 'page' && ee_property_hook_affects_filters($propertyRow);

    if (!$shouldReindexSearch && !$shouldRefreshFilters) {
        return;
    }

    if ($shouldReindexSearch) {
        scheduleSearchEntityReindex($entityType, $entityId, $languageCode);
    }

    if (!$shouldRefreshFilters) {
        return;
    }

    $pageRow = ee_page_hook_context($entityId);
    if ($pageRow === null) {
        return;
    }

    $categoryId = (int) ($pageRow['category_id'] ?? 0);
    $pageStatus = strtolower(trim((string) ($pageRow['status'] ?? '')));
    $languageCode = (string) ($pageRow['language_code'] ?? $languageCode);
    if ($categoryId > 0 && $pageStatus === 'active') {
        scheduleCategoryFiltersRefresh([$categoryId], $languageCode);
    }
}

/**
 * Обработчик хука ПЕРЕД обновлением значения свойства
 */
function preUpdatePropertiesHandler(?int $valueId, array $propertyData): void {
    return;
}

/**
 * Обработчик хука для синхронизации свойств при смене типа категории
 */
function afterUpdateCategoryDataHandler(int $categoryId, array $categoryData, string $method): void {
    if ($method == 'update' && !empty($categoryData['oldCategoryType'])) {
        try {
            $languageCode = (string) ($categoryData['language_code'] ?? ENV_DEF_LANG);
            $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
            $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
            $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
            if (!$objectModelCategoriesTypes || !$objectModelCategories || !$objectModelProperties) {
                throw new \Exception('Не удалось получить одну из моделей для синхронизации типов');
            }
            $allTypes = $objectModelCategoriesTypes->getAllTypes(false, true, $categoryData['type_id'], $languageCode);
            $arrAllTypes = array_unique(array_map(function ($item) {
                        return $item['type_id'];
                    }, $allTypes));
            $oldAllCategory = $objectModelCategories->getCategoryDescendantsShort($categoryId, $languageCode);
            foreach ($oldAllCategory as $cat) {
                if (!in_array($cat['type_id'], $arrAllTypes) || $cat['category_id'] == $categoryId) {
                    // Прямой запрос, чтобы не вызвать хук повторно
                    SafeMySQL::gi()->query('UPDATE ?n SET type_id = ?i WHERE category_id = ?i',
                            Constants::CATEGORIES_TABLE, $categoryData['type_id'], $cat['category_id']);
                    $allPages = $objectModelCategories->getCategoryPages($cat['category_id'], $languageCode);
                    // ID наборов свойств для НОВОГО типа текущей категории $cat['category_id']
                    // Здесь нужно получить ID наборов для $categoryData['type_id'], а не для $allTypeIds
                    $setIdsForNewType = $objectModelCategoriesTypes->getCategoriesTypeSetsData([$categoryData['type_id']]);
                    $objects['objectModelProperties'] = $objectModelProperties;
                    $objects['objectModelCategoriesTypes'] = $objectModelCategoriesTypes;
                    $objects['objectModelCategories'] = $objectModelCategories;
                    // Вызываем синхронизацию свойств для текущей категории/страниц
                    updatePropertiesForAnEntity([$cat['category_id']], $allPages, $setIdsForNewType, $objects);
                }
            }
        } catch (\Throwable $e) {
            new ErrorLogger('Hook error (afterUpdateCategoryDataHandler - type change): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
                'category_id' => $categoryId, 'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }
}

/**
 * Обработчик хука для синхронизации свойств при смене категории страницы
 */
function afterUpdatePageDataHandler(int $pageId, array $pageData, string $method): void {
    if ($method !== 'update') {
        return;
    }
    $newCategoryId = (int) ($pageData['category_id'] ?? 0);
    $oldCategoryId = (int) ($pageData['old_category_id'] ?? 0);
    if ($pageId <= 0 || !array_key_exists('old_category_id', $pageData) || $newCategoryId === $oldCategoryId) {
        return;
    }
    try {
        $objectModelCategories = SysClass::getModelObject('admin', 'm_categories');
        $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
        $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
        if (!$objectModelCategoriesTypes || !$objectModelCategories || !$objectModelProperties) {
            throw new \Exception('Не удалось получить одну из моделей для синхронизации страницы');
        }
        $objects['objectModelProperties'] = $objectModelProperties;
        $objects['objectModelCategoriesTypes'] = $objectModelCategoriesTypes;
        $objects['objectModelCategories'] = $objectModelCategories;
        updatePropertiesForAnEntity([], [$pageId], [], $objects);
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (afterUpdatePageDataHandler): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'page_id' => $pageId,
            'new_category_id' => $newCategoryId,
            'old_category_id' => $oldCategoryId,
            'trace' => $e->getTraceAsString(),
        ]);
        throw $e;
    }
}

/**
 * Обработчик хука после сохранения свойства для каскадной поисковой переиндексации затронутых сущностей.
 */
function afterUpdatePropertySearchHandler(int $propertyId, array $propertyData, string $method): void {
    if ($propertyId <= 0) {
        return;
    }

    $categoryIds = getAffectedCategoryIdsByPropertyIds([$propertyId]);
    if ($categoryIds !== []) {
        scheduleSearchBranchReindexResolved($categoryIds);
        scheduleCategoryFiltersRefreshResolved($categoryIds);
    }
}

/**
 * Обработчик хука для пересчёта materialized-фильтров после сохранения страницы.
 */
function afterUpdatePageFiltersHandler(int $pageId, array $pageData, string $method): void {
    if ($pageId <= 0 || !in_array($method, ['insert', 'update'], true)) {
        return;
    }

    $languageCode = (string) ($pageData['language_code'] ?? ENV_DEF_LANG);
    $newCategoryId = (int) ($pageData['category_id'] ?? 0);
    $before = ee_hook_before_snapshot($pageData);
    $oldCategoryId = (int) ($before['category_id'] ?? ($pageData['old_category_id'] ?? 0));
    $oldLanguageCode = (string) ($before['language_code'] ?? $languageCode);

    if ($method === 'update' && !ee_hook_any_field_changed($pageData, ['category_id', 'status', 'language_code'])) {
        return;
    }

    if ($oldCategoryId > 0) {
        scheduleCategoryFiltersRefresh([$oldCategoryId], $oldLanguageCode);
    }
    if ($newCategoryId > 0) {
        scheduleCategoryFiltersRefresh([$newCategoryId], $languageCode);
    }
}

/**
 * Пересчитывает фильтры при структурном изменении категории.
 */
function afterUpdateCategoryFiltersHandler(int $categoryId, array $categoryData, string $method): void {
    if ($categoryId <= 0) {
        return;
    }

    $languageCode = (string) ($categoryData['language_code'] ?? ENV_DEF_LANG);
    $before = ee_hook_before_snapshot($categoryData);
    $oldLanguageCode = (string) ($before['language_code'] ?? $languageCode);
    $oldParentId = (int) ($before['parent_id'] ?? ($categoryData['old_parent_id'] ?? 0));
    $newParentId = (int) ($categoryData['parent_id'] ?? 0);

    if ($method === 'update' && !ee_hook_any_field_changed($categoryData, ['parent_id', 'language_code'])) {
        return;
    }

    $oldCategoryTargets = array_values(array_unique(array_filter([$categoryId, $oldParentId], static fn($id): bool => (int) $id > 0)));
    $newCategoryTargets = array_values(array_unique(array_filter([$categoryId, $newParentId], static fn($id): bool => (int) $id > 0)));

    if ($oldCategoryTargets !== []) {
        scheduleCategoryFiltersRefresh($oldCategoryTargets, $oldLanguageCode);
    }
    if ($newCategoryTargets !== []) {
        scheduleCategoryFiltersRefresh($newCategoryTargets, $languageCode);
    }
}

/**
 * Обработчик хука для индексации категории после сохранения
 */
function createSearchIndexCategory(int $categoryId, array $categoryData, string $method): void {
    if ($categoryId <= 0) {
        return;
    }

    try {
        $languageCode = (string) ($categoryData['language_code'] ?? ENV_DEF_LANG);
        $searchOwnFields = ['title', 'short_description', 'description', 'status'];
        $branchFields = ['parent_id', 'slug', 'route_path', 'language_code', 'search_enabled', 'search_scope_mask'];
        $needsBranchReindex = $method === 'insert' || ee_hook_any_field_changed($categoryData, $branchFields);
        $needsOwnReindex = $method === 'insert' || ee_hook_any_field_changed($categoryData, $searchOwnFields);

        if (!$needsBranchReindex && !$needsOwnReindex) {
            return;
        }

        if ($method === 'update' && ee_hook_field_changed($categoryData, 'language_code')) {
            $searchEngine = new ClassSearchEngine();
            $searchEngine->removeIndexEntry('category', $categoryId);
        }

        if ($needsBranchReindex) {
            scheduleSearchBranchReindex([$categoryId], $languageCode);
            return;
        }

        scheduleSearchEntityReindex('category', $categoryId, $languageCode);
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (createSearchIndexCategory): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'category_id' => $categoryId, 'method' => $method, 'trace' => $e->getTraceAsString()
        ]);
    }
}

/**
 * Очищает публичный HTML cache только при реальных публично-значимых изменениях страницы.
 */
function afterUpdatePageCacheHandler(int $pageId, array $pageData, string $method): void {
    if ($pageId <= 0 || !in_array($method, ['insert', 'update'], true)) {
        return;
    }

    if ($method === 'insert' || ee_hook_any_field_changed($pageData, [
        'category_id',
        'slug',
        'route_path',
        'language_code',
        'status',
    ])) {
        \classes\system\Router::clearRouteCache();
    }

    if ($method === 'update' && !ee_hook_any_field_changed($pageData, [
        'title',
        'short_description',
        'description',
        'status',
        'category_id',
        'slug',
        'route_path',
        'language_code',
    ])) {
        return;
    }

    clearPublicHtmlCacheAfterContentMutation($pageId, $pageData, $method);
}

/**
 * Очищает публичный HTML cache только при реальных публично-значимых изменениях категории.
 */
function afterUpdateCategoryCacheHandler(int $categoryId, array $categoryData, string $method): void {
    if ($categoryId <= 0 || !in_array($method, ['insert', 'update'], true)) {
        return;
    }

    if ($method === 'insert' || ee_hook_any_field_changed($categoryData, ['status', 'parent_id', 'slug', 'route_path', 'language_code'])) {
        \classes\system\Router::clearRouteCache();
    }

    if ($method === 'update' && !ee_hook_any_field_changed($categoryData, [
        'title',
        'short_description',
        'description',
        'status',
        'parent_id',
        'type_id',
        'slug',
        'route_path',
        'language_code',
    ])) {
        return;
    }

    clearPublicHtmlCacheAfterContentMutation($categoryId, $categoryData, $method);
}

/**
 * Обработчик хука для удаления категории из индекса
 */
function deleteSearchIndexCategory(int $categoryId, $categoryData = null, string $method = 'delete'): void {
    if ($categoryId <= 0) {
        return;
    }
    try {
        $searchEngine = new ClassSearchEngine();
        $searchEngine->removeIndexEntry('category', $categoryId);
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (deleteSearchIndexCategory): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'category_id' => $categoryId, 'method' => $method, 'trace' => $e->getTraceAsString()
        ]);
    }
}

/**
 * Удаляет materialized-фильтры категории после её удаления.
 */
function deleteCategoryFiltersHandler(int $categoryId, $categoryData = null, string $method = 'delete'): void {
    if ($categoryId <= 0) {
        return;
    }
    try {
        $languageCode = is_array($categoryData) && !empty($categoryData['language_code'])
            ? (string) $categoryData['language_code']
            : ENV_DEF_LANG;
        $serviceModel = SysClass::getModelObject('admin', 'm_filters');
        if ($serviceModel) {
            $serviceModel->clearFilters('category', $categoryId, $languageCode);
        }
        $oldParentId = is_array($categoryData) ? (int) ($categoryData['parent_id'] ?? 0) : 0;
        if ($oldParentId > 0) {
            scheduleCategoryFiltersRefresh([$oldParentId], $languageCode);
        }
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (deleteCategoryFiltersHandler): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'category_id' => $categoryId,
            'method' => $method,
            'trace' => $e->getTraceAsString(),
        ]);
    }
}

/**
 * Обработчик хука для индексации страницы после сохранения
 */
function createSearchIndexPage(int $pageId, array $pageData, string $method): void {
    if ($pageId <= 0) {
        return;
    }

    try {
        $languageCode = (string) ($pageData['language_code'] ?? ENV_DEF_LANG);
        if ($method === 'update' && !ee_hook_any_field_changed($pageData, [
            'title',
            'short_description',
            'description',
            'status',
            'category_id',
            'slug',
            'route_path',
            'search_enabled',
            'search_scope_mask',
            'language_code',
        ])) {
            return;
        }

        if ($method === 'update' && ee_hook_field_changed($pageData, 'language_code')) {
            $searchEngine = new ClassSearchEngine();
            $searchEngine->removeIndexEntry('page', $pageId);
        }

        scheduleSearchEntityReindex('page', $pageId, $languageCode);
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (createSearchIndexPage): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'page_id' => $pageId, 'method' => $method, 'trace' => $e->getTraceAsString()
        ]);
    }
}

/**
 * Обработчик хука для удаления страницы из индекса
 */
function deleteSearchIndexPage(int $pageId, $pageData = null, string $method = 'delete'): void {
    if ($pageId <= 0) {
        return;
    }
    try {
        $searchEngine = new ClassSearchEngine();
        $searchEngine->removeIndexEntry('page', $pageId);
    } catch (\Throwable $e) {
        new ErrorLogger('Hook error (deleteSearchIndexPage): ' . $e->getMessage(), __FUNCTION__, 'hook_error', [
            'page_id' => $pageId, 'method' => $method, 'trace' => $e->getTraceAsString()
        ]);
    }
}

/**
 * Пересчитывает category-фильтры после удаления страницы.
 */
function deletePageFiltersHandler(int $pageId, $pageData = null, string $method = 'delete'): void {
    if ($pageId <= 0 || !is_array($pageData)) {
        return;
    }
    $categoryId = (int) ($pageData['category_id'] ?? 0);
    $languageCode = (string) ($pageData['language_code'] ?? ENV_DEF_LANG);
    if ($categoryId > 0) {
        scheduleCategoryFiltersRefresh([$categoryId], $languageCode);
    }
}

/**
 * Пересчитывает category-фильтры после rebuild конкретного свойства.
 */
function afterPropertyLifecycleRebuildFiltersHandler(int $propertyId, array $beforePropertyData, array $afterPropertyData, array $result): void {
    if ($propertyId <= 0) {
        return;
    }
    $categoryIds = getAffectedCategoryIdsByPropertyIds([$propertyId]);
    if ($categoryIds !== []) {
        scheduleSearchBranchReindexResolved($categoryIds);
        scheduleCategoryFiltersRefreshResolved($categoryIds);
    }
}

/**
 * Пересчитывает category-фильтры после rebuild типа свойств.
 */
function afterPropertyTypeLifecycleRebuildFiltersHandler(int $typeId, array $beforeTypeData, array $afterTypeData, array $result): void {
    if ($typeId <= 0) {
        return;
    }
    $propertyIds = SafeMySQL::gi()->getCol(
        'SELECT property_id FROM ?n WHERE type_id = ?i',
        Constants::PROPERTIES_TABLE,
        $typeId
    );
    $propertyIds = array_values(array_unique(array_filter(array_map('intval', $propertyIds), static fn(int $id): bool => $id > 0)));
    if ($propertyIds === []) {
        return;
    }
    $categoryIds = getAffectedCategoryIdsByPropertyIds($propertyIds);
    if ($categoryIds !== []) {
        scheduleSearchBranchReindexResolved($categoryIds);
        scheduleCategoryFiltersRefreshResolved($categoryIds);
    }
}

/**
 * Синхронизирует значения свойств для категорий и страниц.
 * Читает действующие назначения отдельно для каждого владельца, в том числе при повторе задания.
 */
function updatePropertiesForAnEntity(
    array $allCategoriesIds,
    array $allPages,
    array $allRequiredSetIds,
    array $models,
    ?int $changedSetId = null,
    array $addedPropertyIds = [],
    array $deletedPropertyIds = [],
    ?int $onlyPropertyId = null
): array {
    $categoryIds = array_values(array_unique(array_filter(
        array_map('intval', $allCategoriesIds),
        static fn(int $id): bool => $id > 0
    )));

    $pageIds = [];
    foreach ($allPages as $page) {
        if (is_array($page) && isset($page['page_id'])) {
            $pageIds[] = (int) $page['page_id'];
            continue;
        }
        if (is_scalar($page)) {
            $pageIds[] = (int) $page;
        }
    }
    $pageIds = array_values(array_unique(array_filter($pageIds, static fn(int $id): bool => $id > 0)));

    $result = [
        'processed_categories' => count($categoryIds),
        'processed_pages' => count($pageIds),
        'deleted_values' => 0,
        'inserted_values' => 0,
    ];

    if (empty($categoryIds) && empty($pageIds)) {
        return $result;
    }

    $requiredSetIds = array_values(array_unique(array_filter(
        array_map('intval', $allRequiredSetIds),
        static fn(int $id): bool => $id > 0
    )));
    $changedSetId = ($changedSetId !== null && $changedSetId > 0) ? $changedSetId : null;
    $runtimeConfig = Hook::filter('propertyLifecycleRuntimeConfig', [
        'chunk_size' => 200,
        'memory_limit' => '512M',
        'set_time_limit' => 0,
    ], 'entity_sync', [
        'category_ids' => $categoryIds,
        'page_ids' => $pageIds,
        'required_set_ids' => $requiredSetIds,
        'changed_set_id' => $changedSetId,
    ]);
    $chunkSize = max(1, (int) ($runtimeConfig['chunk_size'] ?? 200));
    if (!empty($runtimeConfig['memory_limit'])) {
        @ini_set('memory_limit', (string) $runtimeConfig['memory_limit']);
    }
    if (isset($runtimeConfig['set_time_limit'])) {
        @set_time_limit((int) $runtimeConfig['set_time_limit']);
    }

    // Resolve each owner's actual type and language when the job runs.
    $db = SafeMySQL::gi();
    $properties = $models['objectModelProperties'];
    $types = $models['objectModelCategoriesTypes'];
    $sets = [];
    $expectedByType = [];
    $filterCategories = [];
    foreach (['category' => $categoryIds, 'page' => $pageIds] as $entityType => $ids) {
        foreach (array_chunk($ids, $chunkSize) as $chunk) {
            $owners = $entityType === 'category'
                ? $db->getAll('SELECT category_id AS entity_id, category_id, type_id, language_code
                    FROM ?n WHERE category_id IN (?a)', Constants::CATEGORIES_TABLE, $chunk)
                : $db->getAll('SELECT p.page_id AS entity_id, p.category_id, c.type_id, p.language_code
                    FROM ?n AS p LEFT JOIN ?n AS c ON c.category_id = p.category_id
                    WHERE p.page_id IN (?a)', Constants::PAGES_TABLE, Constants::CATEGORIES_TABLE, $chunk);
            $byLanguage = [];
            foreach ($owners as $owner) {
                $byLanguage[$owner['language_code']][(int) $owner['entity_id']] = $owner;
                if ((int) $owner['category_id'] > 0) {
                    $filterCategories[(int) $owner['category_id']] = true;
                }
            }

            foreach ($byLanguage as $language => $entities) {
                $stored = [];
                $scope = $changedSetId === null ? '' : $db->parse(' AND set_id = ?i', $changedSetId);
                if ($onlyPropertyId !== null) {
                    $scope .= $db->parse(' AND property_id = ?i', $onlyPropertyId);
                }
                $addresses = $db->getAll('SELECT entity_id, set_id, property_id, value_id FROM ?n
                    WHERE entity_type = ?s AND entity_id IN (?a) AND language_code = ?s' . $scope,
                    Constants::PROPERTY_VALUES_TABLE, $entityType, array_keys($entities), $language);
                foreach ($addresses as $row) {
                    $stored[$row['entity_id']][$row['set_id']][$row['property_id']] = (int) $row['value_id'];
                }
                $toDelete = [];
                foreach ($entities as $entityId => $owner) {
                    $typeId = (int) $owner['type_id'];
                    if (!isset($expectedByType[$entityType][$language][$typeId])) {
                        $expected = [];
                        foreach ($types->getCategoriesTypeSetsData($typeId) as $setId) {
                            if ($changedSetId !== null && $setId !== $changedSetId) {
                                continue;
                            }
                            $sets[$language][$setId] ??= $properties->getPropertySetData($setId, $language);
                            foreach ($sets[$language][$setId]['properties'] ?? [] as $propertyId => $definition) {
                                if ($onlyPropertyId !== null && $propertyId !== $onlyPropertyId) {
                                    continue;
                                }
                                if (in_array($definition['property_entity_type'], [$entityType, 'all'], true)) {
                                    $expected[$setId][$propertyId] = true;
                                }
                            }
                        }
                        $expectedByType[$entityType][$language][$typeId] = $expected;
                    }
                    $expected = $expectedByType[$entityType][$language][$typeId];
                    $existing = $stored[$entityId] ?? [];
                    foreach ($existing as $setId => $values) {
                        $obsolete = array_diff_key($values, $expected[$setId] ?? []);
                        if ($obsolete !== []) {
                            array_push($toDelete, ...array_values($obsolete));
                            scheduleSearchEntityReindex($entityType, $entityId, $language);
                        }
                    }
                    foreach ($expected as $setId => $members) {
                        foreach (array_diff_key($members, $existing[$setId] ?? []) as $propertyId => $_) {
                            $write = $properties->updatePropertiesValueEntities([
                                'entity_type' => $entityType, 'entity_id' => $entityId,
                                'set_id' => $setId, 'property_id' => $propertyId,
                            ], $language, true);
                            if ($write->isFailure()) {
                                throw new RuntimeException($write->getCode() . ': ' . $write->getMessage());
                            }
                            if ($write->getCode() === 'insert') {
                                $result['inserted_values']++;
                            }
                        }
                    }
                }
                foreach (array_chunk($toDelete, $chunkSize) as $obsolete) {
                    $properties->deletePropertyValues($obsolete);
                    $result['deleted_values'] += $db->affectedRows();
                }
            }
        }
    }
    scheduleCategoryFiltersRefreshResolved(array_keys($filterCategories));
    return $result;
}
