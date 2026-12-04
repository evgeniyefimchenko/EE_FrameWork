<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\ContentWriteTransaction;
use classes\system\EntitySlugService;
use classes\system\EntityTranslationService;
use classes\system\SysClass;
use classes\system\Hook;
use classes\system\Logger;
use classes\system\OperationResult;
use classes\system\StorageCategoryService;

/**
 * Модель работы с категориями
 * @ee-align 257 | @ee-flow 11>3>8
 */
class ModelCategories {

    private const CATEGORY_WRITE_FIELDS = [
        'category_id',
        'type_id',
        'title',
        'slug',
        'route_path',
        'description',
        'short_description',
        'parent_id',
        'status',
        'search_enabled',
        'search_scope_mask',
        'language_code',
    ];

    /**
     * Получает все категории из базы данных
     * Функция возвращает массив категорий, индексированный по идентификаторам категорий
     * В зависимости от переданных параметров, она может возвращать только идентификаторы категорий или полный набор данных
     * @param bool $short Если true, возвращает только идентификаторы категорий. Если false, возвращает все данные
     * @param array $select Массив полей, которые нужно выбрать. Если массив пуст, выбираются все поля ('*')
     * @param string $languageCode Код языка по стандарту ISO 3166-2. По умолчанию используется код из константы ENV_DEF_LANG
     * @return array|bool Массив категорий, индексированный по идентификаторам категорий, или false в случае неудачи
     */
    public function getAllCategories($short = true, array $select = [], string $languageCode = ENV_DEF_LANG): array|bool {
        if ($short) {
            return SafeMySQL::gi()->getInd('category_id', 'SELECT category_id FROM ?n WHERE language_code = ?s', Constants::CATEGORIES_TABLE, $languageCode);
        } else {
            if (!count($select)) {
                $select = ['*'];
            }
            return SafeMySQL::gi()->getInd('category_id', 'SELECT ' . implode(',', $select) . ' FROM ?n WHERE language_code = ?s', Constants::CATEGORIES_TABLE, $languageCode);
        }
    }

    /**
     * Получает данные категорий с возможностью фильтрации, сортировки и пагинации
     * @param string $order Строка, определяющая порядок сортировки (по умолчанию: 'category_id ASC')
     * @param string|null $where Условие для фильтрации (по умолчанию: NULL)
     * @param int $start Индекс начальной записи для пагинации (по умолчанию: 0)
     * @param int $limit Количество записей для извлечения (по умолчанию: 100)
     * @param string $languageCode Код языка по стандарту ISO 3166-2. По умолчанию используется значение из константы ENV_DEF_LANG
     * @return array Массив с двумя ключами: 'data' - массив с данными категорий; 'total_count' - общее количество категорий, соответствующих условию фильтрации
     */
    public function getCategoriesData($order = 'category_id ASC', $where = NULL, $start = 0, $limit = 100, $languageCode = ENV_DEF_LANG) {
        $orderString = $order ? $order : 'category_id ASC';
        $start = $start ? $start : 0;
        $params = [Constants::CATEGORIES_TABLE, $languageCode, $start, $limit];
        if ($where) {
            $whereString = "($where) AND language_code = ?s";
        } else {
            $whereString = "language_code = ?s";
        }
        if ($orderString) {
            $sql_categories = "SELECT `category_id` FROM ?n WHERE $whereString ORDER BY $orderString LIMIT ?i, ?i";
        } else {
            $sql_categories = "SELECT `category_id` FROM ?n WHERE $whereString LIMIT ?i, ?i";
        }
        $res_array = SafeMySQL::gi()->getAll($sql_categories, ...$params);
        $res = [];
        foreach ($res_array as $category) {
            $categoryData = $this->getCategoryData($category['category_id'], $languageCode);
            if ($categoryData !== null) {
                $res[] = $categoryData;
            }
        }
        $sql_count = "SELECT COUNT(*) as total_count FROM ?n WHERE $whereString";
        $total_count = SafeMySQL::gi()->getOne($sql_count, ...array_slice($params, 0, 2));  // передаем первые два параметра (имя таблицы и код языка)
        return [
            'data' => $res,
            'total_count' => $total_count
        ];
    }

    /** @ee-align 257 | @ee-flow 11>3>8 | @ee-intent use one catalog scope and avoid loading detail pages per row */
    public function getAdminCategoriesList(string $order, string $where, int $page, int $limit, string $languageCode): array {
        $db = SafeMySQL::gi();
        $scope = 'FROM ?n AS c
            LEFT JOIN ?n AS p ON c.parent_id = p.category_id
            LEFT JOIN ?n AS t ON c.type_id = t.type_id
            WHERE c.language_code = ?s';
        $args = [Constants::CATEGORIES_TABLE, Constants::CATEGORIES_TABLE, Constants::CATEGORIES_TYPES_TABLE, $languageCode];
        if ($where !== '') {
            $scope .= ' AND (?p)';
            $args[] = $where;
        }
        $total = (int) $db->getOne('SELECT COUNT(*) ' . $scope, ...$args);
        $page = min(max(1, $page), max(1, (int) ceil($total / $limit)));
        $order = $order === '' ? 'c.category_id ASC' : $order . ', c.category_id ASC';
        $columns = 'c.category_id, c.title, c.status, c.search_enabled, c.search_scope_mask, c.created_at, c.updated_at, c.language_code,
            p.title AS parent_title, t.name AS type_name,
            (SELECT COUNT(*) FROM ?n AS child_page WHERE child_page.category_id = c.category_id) AS pages_count';
        $rows = $db->getAll('SELECT ' . $columns . ' ' . $scope . ' ORDER BY ?p LIMIT ?i, ?i',
            Constants::PAGES_TABLE, ...[...$args, $order, ($page - 1) * $limit, $limit]);
        return ['data' => $rows, 'total_count' => $total, 'page' => $page];
    }

    /**
     * Получает все данные категории по её ID вместе с названием родительской категории, если она существует
     * @param int $categoryId ID категории, для которой нужно получить данные
     * @param string $languageCode Код языка по стандарту ISO 3166-2. По умолчанию используется значение из константы ENV_DEF_LANG
     * @return array|null Массив с данными категории или NULL, если категория не найдена
     */
    public function getCategoryData($categoryId, $languageCode = ENV_DEF_LANG) {
        $sql_category = "
            SELECT 
                c.*, 
                p.title as parent_title, 
                t.name as type_name, 
                (SELECT COUNT(*) FROM ?n WHERE category_id = ?i) as pages_count
            FROM ?n AS c 
            LEFT JOIN ?n AS p ON c.parent_id = p.category_id 
            LEFT JOIN ?n AS t ON c.type_id = t.type_id 
            WHERE c.category_id = ?i AND c.language_code = ?s";
        $categoryData = SafeMySQL::gi()->getRow(
                $sql_category,
                Constants::PAGES_TABLE,
                $categoryId,
                Constants::CATEGORIES_TABLE,
                Constants::CATEGORIES_TABLE,
                Constants::CATEGORIES_TYPES_TABLE,
                $categoryId,
                $languageCode
        );
        if (!$categoryData) {
            return null;
        }
        $categoryData['category_path'] = $this->getPatchCategory($categoryData['category_id']);
        $catPath = explode('/', $categoryData['category_path']);
        $categoryData['category_path_text'] = '';
        if (count($catPath) > 1) {
            foreach ($catPath as $categoryId) {
                $categoryData['category_path_text'] .= $this->getCategoryName($categoryId, $languageCode) . '/';
            }
            $categoryData['category_path_text'] = substr($categoryData['category_path_text'], 0, -1);
        } else {
            $categoryData['category_path_text'] = $categoryData['title'];
        }
        return $categoryData;
    }

    /**
     * Получает название категории по её идентификатору и коду языка.
     * Возвращает название категории как строку.
     * @param int $categoryId Идентификатор категории, для которой требуется получить название.
     * @param string $languageCode Код языка по стандарту ISO 3166-2, для которого нужно получить название категории.
     *                              По умолчанию используется значение из константы ENV_DEF_LANG.
     * @return string|null Возвращает название категории или null, если категория с таким идентификатором не найдена.
     */
    public function getCategoryName($categoryId, $languageCode = ENV_DEF_LANG) {
        $sql_category = 'SELECT title FROM ?n WHERE category_id =?i AND language_code = ?s';
        return SafeMySQL::gi()->getOne($sql_category, Constants::CATEGORIES_TABLE, $categoryId, $languageCode);
    }

    /**
     * Вернёт type_id категории по её id
     * @param type $categoryId
     * @param type $languageCode
     * @return type
     */
    public function getCategoryTypeId(int $categoryId, string $languageCode = ENV_DEF_LANG) {
        $sql_category = 'SELECT type_id FROM ?n WHERE category_id =?i AND language_code = ?s';
        return SafeMySQL::gi()->getOne($sql_category, Constants::CATEGORIES_TABLE, $categoryId, $languageCode);
    }

    /**
     * Функция для получения всех категорий в виде многомерного массива (дерева)
     * Исключает определенную категорию и всех ее потомков, а также категории с определенными статусами
     * @param int|null $excludeCategoryID ID категории, которую нужно исключить вместе с ее потомками (по умолчанию null)
     * @param array|null $excludeStatuses Массив статусов, которые нужно исключить (по умолчанию null)
     * @param bool $exclude_null Флаг исключения категории "Без категории"
     * @param string $languageCode Код языка по стандарту ISO 3166-2. По умолчанию используется значение из константы ENV_DEF_LANG
     * @return array Массив, представляющий дерево категорий
     */
    public function getCategoriesTree($excludeCategoryID = null, $excludeStatuses = null, $exclude_null = null, $languageCode = ENV_DEF_LANG) {
        $query = "SELECT * FROM ?n WHERE language_code = ?s";
        $params = [Constants::CATEGORIES_TABLE, $languageCode];
        $categories = SafeMySQL::gi()->getAll($query, ...$params);
        // Исключаем потомков выбранной категории
        if ($excludeCategoryID) {
            $excludedDescendants = $this->getDescendantCategoryIds($categories, $excludeCategoryID);
            $categories = array_filter($categories, function ($category) use ($excludedDescendants, $excludeCategoryID) {
                return !in_array($category['category_id'], $excludedDescendants) && $category['category_id'] != $excludeCategoryID;
            });
        }
        // Фильтруем по статусу, если необходимо
        if ($excludeStatuses !== null && is_array($excludeStatuses)) {
            $categories = array_filter($categories, function ($category) use ($excludeStatuses) {
                return !in_array($category['status'], $excludeStatuses);
            });
        }
        // Строим дерево категорий
        $categoriesArray = [];
        foreach ($categories as $category) {
            $categoriesArray[$category['parent_id'] ?: 0][] = $category;
        }
        $res = $this->buildTree($categoriesArray);
        // Добавляем категорию "Без категории", если нужно
        if (!$exclude_null) {
            array_unshift($res, [
                'status' => 'active',
                'category_id' => 0,
                'title' => 'Без категории',
                'type_id' => 0,
                'parent_id' => null
            ]);
        }
        return $res;
    }

    /**
     * Вспомогательная функция для получения всех потомков указанной категории
     * @param array $categories Массив всех категорий
     * @param int $parentId ID родительской категории
     * @return array Массив ID всех потомков
     */
    private function getDescendantCategoryIds(array $categories, int $parentId) {
        $descendants = [];
        foreach ($categories as $category) {
            if ($category['parent_id'] == $parentId) {
                $descendants[] = $category['category_id'];
                $descendants = array_merge($descendants, $this->getDescendantCategoryIds($categories, $category['category_id']));
            }
        }
        return $descendants;
    }

    /**
     * Получает всех потомков категории по её идентификатору и коду языка, включая саму категорию
     * @param int $categoryId Идентификатор родительской категории
     * @param string $languageCode Код языка по ISO 3166-2
     * @return array Массив с потомками категории, включая вложенные категории и саму категорию
     */
    public function getCategoryDescendantsShort(int $categoryId, string $languageCode = ENV_DEF_LANG): array {
        $descendants = [];
        // Добавляем саму передаваемую категорию
        $sql = "SELECT category_id, type_id, parent_id 
                FROM ?n 
                WHERE category_id = ?i AND language_code = ?s";
        $category = SafeMySQL::gi()->getRow($sql, Constants::CATEGORIES_TABLE, $categoryId, $languageCode);
        if ($category) {
            $descendants[] = $category;
        }
        // Начинаем поиск потомков
        $stack = [$categoryId];
        $visited = [$categoryId => true];
        while (!empty($stack)) {
            $currentId = array_pop($stack);
            $sql = "SELECT category_id, type_id, parent_id 
                    FROM ?n 
                    WHERE parent_id = ?i AND language_code = ?s";
            $children = SafeMySQL::gi()->getAll($sql, Constants::CATEGORIES_TABLE, $currentId, $languageCode);
            foreach ($children as $child) {
                $childId = (int) $child['category_id'];
                if (isset($visited[$childId])) {
                    continue;
                }
                $visited[$childId] = true;
                $descendants[] = $child;
                $stack[] = $childId;
            }
        }
        return $descendants;
    }

    /**
     * Возвращает список ID категории и всех её родителей в рамках указанного языка.
     * Порядок: от ближайшего родителя к корню. При includeSelf=true в конец добавляется сама категория.
     */
    public function getCategoryAncestorIds(int $categoryId, string $languageCode = ENV_DEF_LANG, bool $includeSelf = true): array {
        if ($categoryId <= 0) {
            return [];
        }

        $ancestorIds = [];
        $visited = [];
        $currentId = $categoryId;

        while ($currentId > 0 && !isset($visited[$currentId])) {
            $visited[$currentId] = true;
            $row = SafeMySQL::gi()->getRow(
                'SELECT category_id, parent_id FROM ?n WHERE category_id = ?i AND language_code = ?s LIMIT 1',
                Constants::CATEGORIES_TABLE,
                $currentId,
                $languageCode
            );
            if (!$row) {
                break;
            }
            $parentId = (int) ($row['parent_id'] ?? 0);
            if ($parentId > 0) {
                $ancestorIds[] = $parentId;
            }
            $currentId = $parentId;
        }

        if ($includeSelf) {
            $ancestorIds[] = $categoryId;
        }

        return array_values(array_unique(array_filter(array_map('intval', $ancestorIds), static fn(int $id): bool => $id > 0)));
    }

    /**
     * Рекурсивная функция для построения дерева категорий с учетом уровня вложенности
     * @param array $categories Массив категорий
     * @param int $parentId ID родительской категории, по умолчанию 0
     * @param int $level Текущий уровень вложенности, по умолчанию 0
     * @return array Дерево категорий с уровнями вложенности
     */
    private function buildTree(array $categories, int $parentId = 0, int $level = 0): array {
        $tree = [];
        if (isset($categories[$parentId])) {
            foreach ($categories[$parentId] as $category) {
                $tree[] = [
                    'status' => $category['status'],
                    'category_id' => $category['category_id'],
                    'title' => $category['title'],
                    'type_id' => $category['type_id'],
                    'parent_id' => $category['parent_id'],
                    'level' => $level,
                    'children' => $this->buildTree($categories, $category['category_id'], $level + 1)
                ];
            }
        }
        return $tree;
    }

    /**
     * Обновляет существующую запись категории или создает новую
     * @param array $categoryData Ассоциативный массив с данными категории
     * @param string $languageCode Код языка (по умолчанию ENV_DEF_LANG)
     * @return OperationResult
     */
    public function updateCategoryData(array $categoryData = [], string $languageCode = ENV_DEF_LANG): OperationResult {
        return ContentWriteTransaction::run(fn() => $this->saveCategoryData($categoryData, $languageCode, false));
    }

    public function createStorageCategory(array $data, string $languageCode): OperationResult {
        unset($data['category_id']);
        try {
            return ContentWriteTransaction::run(fn() => $this->saveCategoryData($data, $languageCode, true));
        } finally {
            StorageCategoryService::clearCache();
        }
    }

    private function saveCategoryData(array $categoryData, string $languageCode, bool $createStorage): OperationResult {
        try {
            $db = $this->db ?? SafeMySQL::gi(); // Используем $this->db если есть, иначе gi()
            if ($createStorage || (!empty($categoryData['category_id']) && in_array((int) $categoryData['category_id'], StorageCategoryService::rootIds(), true))) {
                $categoryData['status'] = 'hidden';
                $categoryData['search_enabled'] = 0;
                $categoryData['search_scope_mask'] = 0;
            }
            $urlPolicyId = (int) ($categoryData['url_policy_id'] ?? 0);
            $hasSearchControls = array_key_exists('search_enabled', $categoryData)
                || array_key_exists('search_scope_mask', $categoryData)
                || array_key_exists('search_scope_public', $categoryData)
                || array_key_exists('search_scope_manager', $categoryData)
                || array_key_exists('search_scope_admin', $categoryData);
            $normalizedSearchEnabled = null;
            $normalizedSearchScopeMask = null;
            if ($hasSearchControls) {
                $normalizedSearchEnabled = !empty($categoryData['search_enabled'])
                    && !in_array((string) $categoryData['search_enabled'], ['0', 'false', 'off'], true)
                    ? 1
                    : 0;
                if (array_key_exists('search_scope_mask', $categoryData) && is_numeric($categoryData['search_scope_mask'])) {
                    $normalizedSearchScopeMask = max(0, min(Constants::SEARCH_SCOPE_ALL, (int) $categoryData['search_scope_mask']));
                } else {
                    $normalizedSearchScopeMask = 0;
                    if (!empty($categoryData['search_scope_public'])) {
                        $normalizedSearchScopeMask |= Constants::SEARCH_SCOPE_PUBLIC;
                    }
                    if (!empty($categoryData['search_scope_manager'])) {
                        $normalizedSearchScopeMask |= Constants::SEARCH_SCOPE_MANAGER;
                    }
                    if (!empty($categoryData['search_scope_admin'])) {
                        $normalizedSearchScopeMask |= Constants::SEARCH_SCOPE_ADMIN;
                    }
                }
            }
            $categoryData = $db->filterArray($categoryData, self::CATEGORY_WRITE_FIELDS);
            if ($hasSearchControls) {
                $categoryData['search_enabled'] = $normalizedSearchEnabled;
                $categoryData['search_scope_mask'] = $normalizedSearchScopeMask;
            }
            // Применяем trim только к строкам
            $categoryData = array_map(function ($value) {
                return is_string($value) ? trim($value) : $value;
            }, $categoryData);
            $categoryData = SysClass::ee_convertArrayValuesToNumbers($categoryData); // Конвертируем числовые строки
            foreach (['title', 'short_description'] as $textField) {
                if (array_key_exists($textField, $categoryData)) {
                    $categoryData[$textField] = SysClass::ee_normalizeTextForStorage($categoryData[$textField]);
                }
            }
            $categoryData['parent_id'] = isset($categoryData['parent_id']) && (int) $categoryData['parent_id'] !== 0 ? (int) $categoryData['parent_id'] : NULL;
            $categoryData['language_code'] = $languageCode;
            if (empty($categoryData['type_id']) || !is_numeric($categoryData['type_id'])) {
                Logger::warning('category_validation', 'Не указан или некорректен ID типа категории', $categoryData, ['initiator' => __FUNCTION__]);
                return OperationResult::validation('Не указан или некорректен ID типа категории', $categoryData);
            }
            $categoryData['type_id'] = (int) $categoryData['type_id'];
            if (!empty($categoryData['parent_id'])) {
                $parent_type_id = $db->getOne('SELECT type_id FROM ?n WHERE category_id = ?i AND language_code = ?s', Constants::CATEGORIES_TABLE, $categoryData['parent_id'], $languageCode);
                $categoryId = (int) ($categoryData['category_id'] ?? 0);
                if ($categoryId && in_array($categoryId, $this->getCategoryAncestorIds($categoryData['parent_id'], $languageCode), true)) {
                    return OperationResult::validation('Категория не может быть родителем себя или предка.', ['category_id' => $categoryId]);
                }
                if (!$parent_type_id) {
                    Logger::warning('category_validation', 'Родительская категория не найдена', $categoryData, ['initiator' => __FUNCTION__]);
                    return OperationResult::validation('Родительская категория не найдена', $categoryData);
                }
                $objectModelCategoriesTypes = SysClass::getModelObject('admin', 'm_categories_types');
                if (!$objectModelCategoriesTypes) {
                    Logger::error('category_validation', 'Не удалось получить модель m_categories_types', $categoryData, ['initiator' => __FUNCTION__]);
                    return OperationResult::failure('Не удалось получить модель m_categories_types', 'category_validation_error', $categoryData);
                }

                $allAvailableTypesData = $objectModelCategoriesTypes->getAllTypes(false, false, $parent_type_id, $languageCode);
                // Вызываем ваш приватный метод getTypeIds
                $allAvailableTypeIds = $this->getTypeIds($allAvailableTypesData); // Передаем только данные типов

                $sameTypeTree = (int)$categoryData['type_id'] === (int)$parent_type_id;
                if (!$sameTypeTree && !in_array($categoryData['type_id'], $allAvailableTypeIds)) {
                    Logger::warning('category_validation', 'Выбранный тип не может быть дочерним для родительской категории', $categoryData, ['initiator' => __FUNCTION__]);
                    return OperationResult::validation('Выбранный тип не может быть дочерним для родительской категории', $categoryData);
                }
            }
            if (empty($categoryData['title'])) {
                Logger::warning('category_validation', 'Заголовок категории не может быть пустым', $categoryData, ['initiator' => __FUNCTION__]);
                return OperationResult::validation('Заголовок категории не может быть пустым', $categoryData);
            }
            if (!isset($categoryData['description'])) {
                $categoryData['description'] = $categoryData['title'];
            }
            if (!isset($categoryData['status']) || !in_array($categoryData['status'], ['active', 'hidden', 'disabled'])) {
                $categoryData['status'] = 'active';
            }
            $method = '';
            $categoryId = 0;
            $oldTypeId = null;
            $oldCategoryRow = null;
            if (!empty($categoryData['category_id']) && is_numeric($categoryData['category_id'])) {
                $method = 'update';
                $categoryId = (int) $categoryData['category_id'];
                $oldCategoryRow = $db->getRow(
                    'SELECT type_id, parent_id, language_code, slug, route_path, title, short_description, description, status, search_enabled, search_scope_mask FROM ?n WHERE category_id = ?i LIMIT 1 FOR UPDATE',
                    Constants::CATEGORIES_TABLE,
                    $categoryId
                ) ?: null;
                $oldTypeId = (int) ($oldCategoryRow['type_id'] ?? 0);
                $method = 'update';
            } else {
                $method = 'insert';
                $existingCategory = $db->getRow(
                        "SELECT `category_id` FROM ?n WHERE `title` = ?s AND type_id = ?i AND language_code = ?s",
                        Constants::CATEGORIES_TABLE, $categoryData['title'], $categoryData['type_id'], $languageCode
                );
                if ($existingCategory) {
                    Logger::warning('duplicate_category', 'Категория с таким названием и типом уже существует для данного языка', $categoryData, ['initiator' => __FUNCTION__]);
                    return OperationResult::failure('Категория с таким названием и типом уже существует для данного языка', 'duplicate_category', $categoryData);
                }
                $categoryId = 0;
            }

            if (is_array($oldCategoryRow) && empty($categoryData['slug'])) {
                $categoryData['slug'] = (string) ($oldCategoryRow['slug'] ?? '');
                $categoryData['preserve_existing_slug'] = (string) ($categoryData['slug'] ?? '') !== '';
            }
            $categoryData['url_policy_id'] = $urlPolicyId;
            $categoryData['slug'] = EntitySlugService::generateCategorySlug($categoryData, $categoryId > 0 ? $categoryId : null);
            if (is_array($oldCategoryRow) && !array_key_exists('route_path', $categoryData)) {
                $categoryData['route_path'] = (string) ($oldCategoryRow['route_path'] ?? '');
            }
            $categoryData['route_path'] = EntitySlugService::generateCategoryRoutePath($categoryData, $categoryId > 0 ? $categoryId : null);
            if ((string) ($categoryData['route_path'] ?? '') === '') {
                $categoryData['route_path'] = null;
            }
            unset($categoryData['preserve_existing_slug'], $categoryData['url_policy_id']);

            if ($method === 'update') {
                unset($categoryData['category_id']);
                $sql = "UPDATE ?n SET ?u WHERE `category_id` = ?i AND language_code = ?s";
                $result = $db->query($sql, Constants::CATEGORIES_TABLE, $categoryData, $categoryId, $languageCode);
                if ($result === false) {
                    Logger::error('category_sql_error', 'Ошибка SQL при обновлении категории', ['query' => $db->lastQuery(), 'data' => $categoryData], ['initiator' => __FUNCTION__]);
                    return OperationResult::failure('Ошибка SQL при обновлении категории', 'sql_error', ['query' => $db->lastQuery(), 'data' => $categoryData]);
                }
                if ($oldTypeId !== null && $oldTypeId != $categoryData['type_id']) {
                    $categoryData['oldCategoryType'] = $oldTypeId;
                }
                if (is_array($oldCategoryRow)) {
                    $categoryData['old_parent_id'] = $oldCategoryRow['parent_id'] ?? null;
                    $categoryData['language_code'] = $categoryData['language_code'] ?? ($oldCategoryRow['language_code'] ?? $languageCode);
                    $categoryData['_hook_before'] = $oldCategoryRow;
                }
            } else {
                unset($categoryData['category_id']);
                $sql = "INSERT INTO ?n SET ?u";
                $result = $db->query($sql, Constants::CATEGORIES_TABLE, $categoryData);
                if (!$result) {
                    Logger::error('category_sql_error', 'Ошибка SQL при создании категории', ['query' => $db->lastQuery(), 'data' => $categoryData], ['initiator' => __FUNCTION__]);
                    return OperationResult::failure('Ошибка SQL при создании категории', 'sql_error', ['query' => $db->lastQuery(), 'data' => $categoryData]);
                }
                $categoryId = $db->insertId();
                if (!$categoryId) {
                    Logger::error('category_sql_error', 'Не удалось получить ID после создания категории', $categoryData, ['initiator' => __FUNCTION__]);
                    return OperationResult::failure('Не удалось получить ID после создания категории', 'sql_error', $categoryData);
                }
                if ($createStorage) {
                    StorageCategoryService::mark((int) $categoryId);
                }
            }
            $categoryData['category_id'] = $categoryId;
            if ($method == 'insert') {
                $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
                if ($objectModelProperties) {
                    $objectModelProperties->createPropertiesValueEntities('category', $categoryId, $categoryData);
                } else {
                    throw new \Exception('Не удалось получить модель m_properties для создания свойств');
                }
            }
            StorageCategoryService::clearCache();
            EntityTranslationService::ensureEntity('category', (int) $categoryId);
            Hook::run('afterUpdateCategoryData', $categoryId, $categoryData, $method);
            return OperationResult::success($categoryId, '', $method === 'insert' ? 'created' : 'updated');
        } catch (\Throwable $e) {
            Logger::error('category_error', 'Исключение при обновлении/создании категории: ' . $e->getMessage(), ['categoryData' => $categoryData ?? [], 'exception' => $e], ['initiator' => __FUNCTION__, 'include_trace' => true]);
            return OperationResult::failure('Исключение при обновлении/создании категории: ' . $e->getMessage(), 'category_exception', ['categoryData' => $categoryData ?? []]);
        }
    }

    /**
     * Удаляет категорию и связанные данные
     * Проверяет наличие дочерних категорий или страниц перед удалением
     * @param int $categoryId Идентификатор категории для удаления
     * @return OperationResult
     */
    public function deleteCategory(int $categoryId): OperationResult {
        if ($categoryId <= 0) {
            Logger::warning('delete_category', 'Неверный ID категории для удаления', ['categoryId' => $categoryId], [
                'initiator' => __FUNCTION__,
                'include_trace' => false,
            ]);
            return OperationResult::validation('Неверный ID категории для удаления', ['categoryId' => $categoryId]);
        }
        try {
            $categoryData = SafeMySQL::gi()->getRow(
                'SELECT category_id, parent_id, language_code FROM ?n WHERE category_id = ?i LIMIT 1',
                Constants::CATEGORIES_TABLE,
                $categoryId
            ) ?: null;
            $sql_check_children = "SELECT COUNT(*) FROM ?n WHERE parent_id = ?i";
            $count_children = SafeMySQL::gi()->getOne($sql_check_children, Constants::CATEGORIES_TABLE, $categoryId);
            if ($count_children > 0) {
                Logger::warning('delete_category', 'Нельзя удалить категорию, у которой есть дочерние категории', ['categoryId' => $categoryId], [
                    'initiator' => __FUNCTION__,
                    'include_trace' => false,
                ]);
                return OperationResult::failure('Нельзя удалить категорию, у которой есть дочерние категории', 'delete_category_blocked', ['categoryId' => $categoryId]);
            }
            $sql_check_pages = "SELECT COUNT(*) FROM ?n WHERE category_id = ?i";
            $count_pages = SafeMySQL::gi()->getOne($sql_check_pages, Constants::PAGES_TABLE, $categoryId);
            if ($count_pages > 0) {
                Logger::warning('delete_category', 'Нельзя удалить категорию, в которой есть страницы', ['categoryId' => $categoryId], [
                    'initiator' => __FUNCTION__,
                    'include_trace' => false,
                ]);
                return OperationResult::failure('Нельзя удалить категорию, в которой есть страницы', 'delete_category_blocked', ['categoryId' => $categoryId]);
            }
            SafeMySQL::gi()->query("START TRANSACTION");
            $objectModelProperties = SysClass::getModelObject('admin', 'm_properties');
            $resProp = $objectModelProperties->deleteAllpropertiesValuesEntity($categoryId, 'category');
            if ($resProp instanceof OperationResult && $resProp->isFailure()) {
                SafeMySQL::gi()->query("ROLLBACK");
                return $resProp;
            }
            $sql_delete_category = "DELETE FROM ?n WHERE category_id = ?i";
            $result = SafeMySQL::gi()->query($sql_delete_category, Constants::CATEGORIES_TABLE, $categoryId);
            if ($result && SafeMySQL::gi()->affectedRows() > 0) {
                StorageCategoryService::forget($categoryId);
                \classes\system\AdminCategoryGroups::forgetCategory($categoryId);
                EntityTranslationService::removeEntityTranslation('category', (int) $categoryId);
                Hook::run('afterDeleteCategory', $categoryId, $categoryData, 'delete');
                SafeMySQL::gi()->query("COMMIT");
                return OperationResult::success(['category_id' => $categoryId], '', 'deleted');
            } else {
                SafeMySQL::gi()->query("ROLLBACK");
                Logger::error('delete_category', 'Ошибка при выполнении запроса DELETE для категории ' . $categoryId . ' или категория не найдена', ['sql' => SafeMySQL::gi()->lastQuery()], ['initiator' => __FUNCTION__]);
                return OperationResult::failure('Ошибка при выполнении запроса DELETE для категории ' . $categoryId . ' или категория не найдена', 'delete_category_sql_error', ['sql' => SafeMySQL::gi()->lastQuery()]);
            }
        } catch (\Throwable $e) {
            SafeMySQL::gi()->query("ROLLBACK");
            Logger::error('delete_category', 'Исключение при удалении категории: ' . $e->getMessage(), ['categoryId' => $categoryId, 'exception' => $e], ['initiator' => __FUNCTION__, 'include_trace' => true]);
            return OperationResult::failure('Исключение при удалении категории: ' . $e->getMessage(), 'delete_category_exception', ['categoryId' => $categoryId]);
        }
    }

    /**
     * Быстро обновляет участие в поиске для категории и всех её дочерних категорий в рамках языка.
     */
    public function updateCategorySearchBranchState(int $categoryId, bool $searchEnabled, string $languageCode = ENV_DEF_LANG): OperationResult {
        if ($categoryId <= 0) {
            return OperationResult::validation('Неверный ID категории', ['category_id' => $categoryId]);
        }

        try {
            $languageCode = strtoupper(trim($languageCode)) ?: ENV_DEF_LANG;
            $categoryData = $this->getCategoryData($categoryId, $languageCode);
            if (!is_array($categoryData) || empty($categoryData['category_id'])) {
                return OperationResult::failure('Категория не найдена', 'category_not_found', [
                    'category_id' => $categoryId,
                    'language_code' => $languageCode,
                ]);
            }

            $branchRows = $this->getCategoryDescendantsShort($categoryId, $languageCode);
            $branchCategoryIds = array_values(array_unique(array_filter(array_map(
                static fn(array $row): int => (int) ($row['category_id'] ?? 0),
                (array) $branchRows
            ), static fn(int $id): bool => $id > 0)));
            if ($branchCategoryIds === []) {
                $branchCategoryIds = [$categoryId];
            }
            if ($searchEnabled) {
                $branchCategoryIds = array_values(array_filter($branchCategoryIds, static fn(int $id): bool => !StorageCategoryService::contains($id)));
                if ($branchCategoryIds === []) {
                    return OperationResult::validation('Поиск отключён для служебного хранилища', ['category_id' => $categoryId]);
                }
            }

            SafeMySQL::gi()->query(
                'UPDATE ?n SET search_enabled = ?i WHERE category_id IN (?a) AND language_code = ?s',
                Constants::CATEGORIES_TABLE,
                $searchEnabled ? 1 : 0,
                $branchCategoryIds,
                $languageCode
            );

            if ($searchEnabled) {
                SafeMySQL::gi()->query(
                    'UPDATE ?n SET search_scope_mask = ?i WHERE category_id IN (?a) AND language_code = ?s AND search_scope_mask = 0',
                    Constants::CATEGORIES_TABLE,
                    Constants::SEARCH_SCOPE_ALL,
                    $branchCategoryIds,
                    $languageCode
                );
            }

            scheduleSearchBranchReindex($branchCategoryIds, $languageCode);
            schedulePublicHtmlCacheClear(__FUNCTION__, [
                'category_id' => $categoryId,
                'language_code' => $languageCode,
                'affected_categories' => $branchCategoryIds,
                'search_enabled' => $searchEnabled ? 1 : 0,
            ]);

            return OperationResult::success([
                'category_id' => $categoryId,
                'affected_categories' => $branchCategoryIds,
            ], '', 'updated');
        } catch (\Throwable $e) {
            Logger::error('category_search_branch', 'Ошибка при обновлении поиска для ветки категории: ' . $e->getMessage(), [
                'category_id' => $categoryId,
                'language_code' => $languageCode,
                'search_enabled' => $searchEnabled ? 1 : 0,
                'exception' => $e,
            ], ['initiator' => __FUNCTION__, 'include_trace' => true]);

            return OperationResult::failure(
                'Ошибка при обновлении поиска для ветки категории: ' . $e->getMessage(),
                'category_search_branch_error',
                ['category_id' => $categoryId]
            );
        }
    }

    /**
     * Вернёт все сущности категории или множества категорий
     * @param int|array $categoryIds ID категории
     * @param string $languageCode Код языка по стандарту ISO 3166-2. По умолчанию используется значение из константы ENV_DEF_LANG
     * @return type
     */
    public function getCategoryPages(int|array $categoryIds = 0, $languageCode = ENV_DEF_LANG) {
        if (!is_array($categoryIds)) {
            $categoryIds = [$categoryIds];
        }
        if (!$categoryIds) {
            return [];
        }
        $sql = 'SELECT page_id, title, status, short_description, parent_page_id FROM ?n WHERE category_id IN (?a)';
        $db = SafeMySQL::gi();
        return $languageCode === null
            ? $db->getAll($sql, Constants::PAGES_TABLE, $categoryIds)
            : $db->getAll($sql . ' AND language_code = ?s', Constants::PAGES_TABLE, $categoryIds, $languageCode);
    }

    /**
     * Получает иерархический массив всех родительских категорий для указанной категории
     * @param int   $categoryId Идентификатор категории для поиска родительских категорий
     * @param array $categories   Массив категорий для поиска внутри
     * @return array Иерархический массив родительских категорий
     */
    private function getParentCategoriesHierarchy(int $categoryId, array $categories): array {
        $parentIds = [];
        foreach ($categories as $category) {
            if ($category['category_id'] == $categoryId) {
                if ($category['parent_id']) {
                    $parentIds[] = (int) $category['parent_id'];
                    $parentIds = array_merge($parentIds, $this->getParentCategoriesHierarchy($category['parent_id'], $categories));
                }
                break;
            }
        }
        return array_reverse($parentIds);
    }

    /**
     * Получает путь категории в виде строки, включая родительские категории
     * @param int $categoryId Идентификатор категории, для которой нужно получить путь
     * @return string Строка, представляющая путь категории в виде "parent/child/grandchild/category_id"
     * Или массив при  $string = false
     */
    public function getPatchCategory(int $categoryId, $string = true) {
        $query = "SELECT category_id, parent_id FROM ?n";
        $categories = SafeMySQL::gi()->getAll($query, Constants::CATEGORIES_TABLE);
        $res = $this->getParentCategoriesHierarchy($categoryId, $categories);
        if (count($res)) {
            return $string ? implode('/', $res) . '/' . $categoryId : array_merge($res, [$categoryId]);
        } else {
            return $categoryId;
        }
    }

    /**
     *  Рекурсивно получает идентификаторы типов из массива
     *  функция перебирает заданный массив и собирает все идентификаторы типов, которые находит
     *  Если элемент в массиве имеет ключ 'children' с собственным массивом, эта функция вызовет себя рекурсивно,
     *  чтобы собрать идентификаторы типов из дочернего массива также
     *  @param array $array Массив, в котором нужно искать идентификаторы типов
     *  @param array $typeIds Ссылка на массив, где хранятся найденные идентификаторы типов
     *  @return array Массив собранных идентификаторов типов
     */
    private function getTypeIds($array, &$typeIds = []) {
        foreach ($array as $item) {
            if (isset($item['type_id'])) {
                $typeIds[] = $item['type_id'];
            }
            if (isset($item['children']) && !empty($item['children'])) {
                $this->getTypeIds($item['children'], $typeIds);
            }
        }
        return $typeIds;
    }

}
