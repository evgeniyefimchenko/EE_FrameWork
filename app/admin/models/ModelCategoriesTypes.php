<?php

use classes\plugins\SafeMySQL;
use classes\system\Constants;
use classes\system\ContentWriteTransaction;
use classes\system\Hook;
use classes\system\Logger;
use classes\system\OperationResult;

/**
 * Модель работы с типами категорий
 */
class ModelCategoriesTypes {

    private const CATEGORY_TYPE_WRITE_FIELDS = [
        'type_id',
        'parent_type_id',
        'name',
        'description',
        'language_code',
    ];

    /**
     * Получает все типы категорий, с учетом определенных параметров фильтрации и структуры
     * Позволяет выборочно включить или исключить определенные типы и их потомков из результата,
     * а также опционально возвращать данные в иерархической структуре
     * @param int|null $excludeTypeID ID типа, который нужно исключить вместе с его потомками
     *                                Если не null, исключает указанный тип и всех его потомков из результата
     * @param bool $flatArray Если true, возвращает плоский массив типов; если false, возвращает иерархический массив
     *                         Плоский массив содержит типы на одном уровне, иерархический - организован как дерево
     * @param int|null $includeTypeID ID типа, начиная с которого и его потомков нужно включить в результат
     *                                Если не null, результат будет ограничен указанным типом и его потомками
     * @param string $languageCode Код языка по стандарту ISO. Используется для выборки типов определенного языка
     *                              По умолчанию используется значение из константы ENV_DEF_LANG
     * @return array Массив типов, организованный в соответствии с указанными параметрами
     *               Может быть как плоским списком, так и иерархически структурированным деревом
     */
    public function getAllTypes(?int $excludeTypeID = null, bool $flatArray = true, ?int $includeTypeID = null, string $languageCode = ENV_DEF_LANG) {
        $sql = "SELECT type_id, parent_type_id, name FROM ?n WHERE language_code = ?s";
        $types = SafeMySQL::gi()->getAll($sql, Constants::CATEGORIES_TYPES_TABLE, $languageCode);
        if ($includeTypeID !== null) {
            // Выводим иерархию начиная с $includeTypeID типа
            $types = $this->includeTypeAndDescendants($types, $includeTypeID);
            return $flatArray ? $types : $this->buildHierarchyType($types, $includeTypeID);
        } elseif ($excludeTypeID > 0) {
            // Исключаем указанный тип и его потомков
            $types = $this->excludeTypeAndDescendants($types, $excludeTypeID);
        }
        return $flatArray ? $types : $this->buildHierarchyType($types);
    }

    /**
     * Возвращает подмножество типов, включая указанный тип и всех его потомков
     * Эта функция используется для создания массива типов, который включает в себя конкретный тип
     * и всех его потомков в иерархической структуре.
     * Это может быть полезно, например, при отображении поддерева типов, начиная с определенного узла
     * @param array $types Исходный массив всех типов, каждый элемент которого содержит ключи 'type_id', 'parent_type_id', и 'name'
     *                     'type_id' - уникальный идентификатор типа,
     *                     'parent_type_id' - ID родительского типа (если таковой имеется)
     * @param int $includeTypeID ID типа, который нужно включить вместе с его потомками
     *                            В результат включаются все типы, соответствующие этому ID и его потомки
     * @return array Отфильтрованный массив, включающий указанный тип и всех его потомков
     *               Массив сохраняет свою исходную структуру, но ограничивается только включенными элементами
     */
    private function includeTypeAndDescendants($types, $includeTypeID) {
        $included_ids = $this->getDescendantTypeIds($types, $includeTypeID);
        $included_ids[] = $includeTypeID; // Включаем сам тип

        return array_filter($types, function ($type) use ($included_ids) {
            return in_array($type['type_id'], $included_ids);
        });
    }

    /**
     * Исключает указанный тип и всех его потомков из массива типов.
     * Эта функция используется для создания массива типов, исключая определенный тип и всех его потомков.
     * Это полезно, например, при отображении иерархической структуры типов без конкретного типа и его дочерних элементов.
     * @param array $types Исходный массив всех типов, каждый элемент которого содержит ключи 'type_id', 'parent_type_id', и 'name'.
     *                     'type_id' - уникальный идентификатор типа,
     *                     'parent_type_id' - ID родительского типа (если таковой имеется).
     * @param int $excludeTypeID ID типа, который нужно исключить вместе с его потомками.
     *                            Все типы, соответствующие этому ID и его потомки, будут удалены из результата.
     * @return array Отфильтрованный массив, исключающий указанный тип и всех его потомков.
     *               Массив сохраняет свою исходную структуру, за исключением удаленных элементов.
     */
    private function excludeTypeAndDescendants($types, $excludeTypeID) {
        $excluded_ids = $this->getDescendantTypeIds($types, $excludeTypeID);
        $excluded_ids[] = $excludeTypeID; // Исключаем также и сам тип
        return array_filter($types, function ($type) use ($excluded_ids) {
            return !in_array($type['type_id'], $excluded_ids);
        });
    }

    /**
     * Рекурсивно собирает ID всех потомков указанного типа
     * Используется внутри других функций для определения потомков заданного типа,
     * включая не только прямых потомков, но и все последующие уровни вложенности
     * @param array $types Массив типов, каждый элемент которого содержит ключи 'type_id' и 'parent_type_id'
     *                     'type_id' - уникальный идентификатор типа,
     *                     'parent_type_id' - ID родительского типа (если таковой имеется)
     * @param int $parent_type_id ID родительского типа, для которого необходимо найти всех потомков
     * @param array &$descendants Массив для сбора ID всех потомков
     *                            Используется для рекурсивного сбора данных и аккумулирования результатов поиска
     *                            Изначально передается пустым и наполняется в процессе выполнения функции
     * @return array Массив, содержащий ID всех потомков указанного типа, включая все уровни вложенности
     */
    private function getDescendantTypeIds($types, $parent_type_id, &$descendants = []) {
        foreach ($types as $type) {
            if ($type['parent_type_id'] == $parent_type_id && !in_array($type['type_id'], $descendants)) {
                $descendants[] = $type['type_id'];
                $this->getDescendantTypeIds($types, $type['type_id'], $descendants);
            }
        }
        return $descendants;
    }

    /**
     * Строит иерархическую структуру типов из переданного массива
     * Преобразует плоский массив типов в многоуровневую иерархическую структуру
     * Каждый тип может иметь дочерние типы, которые представлены в виде вложенного массива 'children'
     * @param array $types Массив типов, каждый элемент которого содержит ключи 'type_id', 'parent_type_id', и 'name'
     *                     'type_id' является уникальным идентификатором типа,
     *                     'parent_type_id' указывает на родительский тип (если есть),
     *                     'name' - название типа
     * @param int|null $rootId ID корневого типа, начиная с которого строится дерево. Если null, строится полное дерево
     *                         Этот параметр позволяет сформировать дерево, начиная с указанного типа и включая всех его потомков
     * @return array Возвращает иерархически организованный массив типов
     *               Если задан $rootId, возвращает дерево, начинающееся с указанного корневого типа и его потомков
     *               В противном случае, возвращает полное дерево со всеми типами
     */
    private function buildHierarchyType($types, $rootId = null) {
        if (empty($types)) {
            return [];
        }
        $children = [];
        $rootElement = null;
        foreach ($types as $type) {
            if ($rootId !== null && $type['type_id'] == $rootId) {
                $rootElement = $type;
            }
            $parentKey = isset($type['parent_type_id']) && $type['parent_type_id'] !== null && $type['parent_type_id'] !== ''
                ? (string) (int) $type['parent_type_id']
                : '__root__';
            $children[$parentKey][] = $type;
        }
        $visited = [];
        $buildTree = function ($parentId) use ($children, &$buildTree, &$visited) {
            if (isset($visited[$parentId])) {
                return [];
            }
            $visited[$parentId] = true;
            $branch = [];
            $parentKey = $parentId === null || $parentId === ''
                ? '__root__'
                : (string) (int) $parentId;
            if (isset($children[$parentKey])) {
                foreach ($children[$parentKey] as $child) {
                    $child['children'] = $buildTree($child['type_id']);
                    $branch[] = $child;
                }
            }
            return $branch;
        };
        // Если rootId задан, возвращаем дерево, начинающееся с rootId
        if ($rootId !== null && $rootElement !== null) {
            $rootElement['children'] = $buildTree($rootId);
            return [$rootElement];
        }
        // В противном случае, возвращаем полное дерево
        return $buildTree(null);
    }

    /**
     * Рекурсивно получает все подчинённые типы по переданному type_id
     * @param int $type_id ID типа, для которого нужно получить подчинённые типы
     * @return array Массив type_id всех подчинённых типов по переданному type_id
     */
    public function getAllTypeChildrensIds($type_id): array {
        return $this->getRelatedTypeIds([(int) $type_id], true);
    }

    /** Родители в порядке от ближайшего. Сам переданный тип в результат не входит. */
    public function getAllTypeParentsIds(int $type_id): array {
        return $this->getRelatedTypeIds([$type_id], false);
    }

    private function getRelatedTypeIds(array $typeIds, bool $descendants, bool $lock = false): array {
        $frontier = $this->normalizeIntegerIds($typeIds);
        $seen = array_fill_keys($frontier, true);
        $related = [];
        $sql = $descendants
            ? 'SELECT type_id FROM ?n WHERE parent_type_id IN (?a)'
            : 'SELECT DISTINCT parent_type_id FROM ?n WHERE type_id IN (?a) AND parent_type_id IS NOT NULL';
        if ($lock) {
            $sql .= ' LOCK IN SHARE MODE';
        }
        while ($frontier) {
            $next = SafeMySQL::gi()->getCol($sql, Constants::CATEGORIES_TYPES_TABLE, $frontier);
            $frontier = [];
            foreach ($next as $id) {
                $id = (int) $id;
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $frontier[] = $id;
                    $related[] = $id;
                }
            }
        }
        return $related;
    }

    /**
     * Получает данные о типах с учетом параметров сортировки, фильтрации, пагинации и языка.
     * @param string $order Параметр для сортировки результатов запроса (по умолчанию: 'type_id ASC').
     * @param string|null $where Условие для фильтрации результатов запроса (по умолчанию: NULL).
     * @param int $start Начальная позиция для выборки результатов запроса (по умолчанию: 0).
     * @param int $limit Максимальное количество результатов для выборки (по умолчанию: 100).
     * @param string $languageCode Код языка по стандарту ISO 3166-2. По умолчанию используется значение из константы ENV_DEF_LANG.
     * @return array Массив, содержащий данные о типах и общее количество типов.
     */
    public function getCategoriesTypesData($order = 'type_id ASC', $where = NULL, $start = 0, $limit = 100, $languageCode = ENV_DEF_LANG) {
        $orderString = $order ?: 'type_id ASC';
        $whereString = $where ? $where . " AND language_code = '$languageCode'" : "WHERE language_code = '$languageCode'";
        $start = $start ?: 0;
        $sql_types = "SELECT type_id FROM ?n $whereString ORDER BY $orderString LIMIT ?i, ?i";
        $res_array = SafeMySQL::gi()->getAll($sql_types, Constants::CATEGORIES_TYPES_TABLE, $start, $limit);
        $res = [];
        foreach ($res_array as $type) {
            $res[] = $this->getCategoriesTypeData($type['type_id'], $languageCode);
        }
        $sql_count = "SELECT COUNT(DISTINCT type_id) as total_count FROM ?n $whereString";
        $total_count = SafeMySQL::gi()->getOne($sql_count, Constants::CATEGORIES_TYPES_TABLE);
        return [
            'data' => $res,
            'total_count' => $total_count
        ];
    }

    /**
     * Получает данные конкретного типа по его ID и языку
     * @param int $type_id ID типа, данные которого необходимо получить
     * @param string $languageCode Код языка по стандарту ISO 3166-2. По умолчанию используется значение из константы ENV_DEF_LANG
     * @return array|null Ассоциативный массив с данными типа или null, если тип не найден
     */
    public function getCategoriesTypeData($type_id, $languageCode = ENV_DEF_LANG) {
        if (!$type_id) {
            return null;
        }
        $sql = "SELECT * FROM ?n WHERE type_id = ?i AND language_code = ?s";
        $typeData = SafeMySQL::gi()->getRow($sql, Constants::CATEGORIES_TYPES_TABLE, $type_id, $languageCode);
        return $typeData;
    }

    /**
     * Обновляет существующий тип или создает новый с учетом языка
     * @param array $typeData Ассоциативный массив с данными типа. Должен содержать ключи 'name' и 'description', и опционально 'type_id'
     * @param string $languageCode Код языка по стандарту ISO 3166-2. По умолчанию используется значение из константы ENV_DEF_LANG
     * @return int|bool ID нового или обновленного типа или false в случае ошибки
     */
    public function updateCategoriesTypeData(array $typeData = [], string $languageCode = ENV_DEF_LANG, ?array $directSetIds = null): OperationResult {
        $db = SafeMySQL::gi();
        $typeData = $db->filterArray($typeData, self::CATEGORY_TYPE_WRITE_FIELDS);
        $typeData = array_map(static fn($value) => is_string($value) ? trim($value) : $value, $typeData);
        if (empty($typeData['name'])) {
            return OperationResult::validation('Не указано имя типа категории', $typeData);
        }
        $typeData['description'] ??= $typeData['name'];
        $typeData['language_code'] = $languageCode;
        $typeId = (int) ($typeData['type_id'] ?? 0);
        unset($typeData['type_id']);

        return ContentWriteTransaction::run(function () use ($db, $typeData, $typeId, $languageCode, $directSetIds): OperationResult {
            // Lock the language tree while validating a move, including simultaneous opposite moves.
            $tree = $db->getInd('type_id', 'SELECT type_id, parent_type_id FROM ?n WHERE language_code = ?s ORDER BY type_id FOR UPDATE',
                Constants::CATEGORIES_TYPES_TABLE, $languageCode);
            if ($typeId && !isset($tree[$typeId])) {
                return OperationResult::validation('Тип категории не найден для выбранного языка', ['type_id' => $typeId]);
            }
            $oldParentId = (int) ($tree[$typeId]['parent_type_id'] ?? 0);
            $parentId = array_key_exists('parent_type_id', $typeData) ? (int) $typeData['parent_type_id'] : $oldParentId;
            $visited = [$typeId => true];
            for ($id = $parentId; $id !== 0; $id = (int) $tree[$id]['parent_type_id']) {
                if (isset($visited[$id]) || !isset($tree[$id])) {
                    return OperationResult::validation('Недопустимый родитель типа категории', ['parent_type_id' => $parentId]);
                }
                $visited[$id] = true;
            }
            $typeData['parent_type_id'] = $parentId ?: null;
            $isNew = !$typeId;
            if ($isNew) {
                if ($this->getIdCategoriesTypeByName($typeData['name'], $languageCode)) {
                    return OperationResult::failure('Тип категории с таким именем уже существует', 'duplicate_category_type');
                }
                $db->query('INSERT INTO ?n SET ?u', Constants::CATEGORIES_TYPES_TABLE, $typeData);
                $typeId = (int) $db->insertId();
            } else {
                $db->query('UPDATE ?n SET ?u WHERE type_id = ?i', Constants::CATEGORIES_TYPES_TABLE, $typeData, $typeId);
            }
            $linksChanged = $directSetIds !== null && $this->replaceDirectSetLinks($typeId, $directSetIds);
            if ($linksChanged || (!$isNew && $parentId !== $oldParentId)) {
                $this->dispatchTypeChange($typeId);
            }
            return OperationResult::success($typeId, '', $isNew ? 'created' : 'updated');
        });
    }

    /**
     * Удалит тип категории
     * @param int $type_id
     */
    public function deleteCategoriesType(int $type_id) {
        try {
            $sql = 'SELECT title FROM ?n WHERE type_id = ?i';
            if ($title = SafeMySQL::gi()->getOne($sql, Constants::CATEGORIES_TABLE, $type_id)) {
                return OperationResult::failure('Нельзя удалить тип категории <b>' . $this->getNameCategoriesType($type_id) . '</b>,'
                    . 'так как он используется категорией <strong>' . $title . '</strong>', 'category_type_delete_blocked', ['type_id' => $type_id]);
            }
            $sql_delete = "DELETE FROM ?n WHERE type_id = ?i";
            $result = SafeMySQL::gi()->query($sql_delete, Constants::CATEGORIES_TYPES_TABLE, $type_id);
            return $result
                ? OperationResult::success(['type_id' => $type_id], '', 'deleted')
                : OperationResult::failure('Ошибка при выполнении запроса DELETE', 'category_type_delete_error', ['type_id' => $type_id]);
        } catch (Exception $e) {
            Logger::error('category_type', $e->getMessage(), ['type_id' => $type_id, 'exception' => $e], ['initiator' => __FUNCTION__, 'include_trace' => true]);
            return OperationResult::failure($e->getMessage(), 'category_type_delete_exception', ['type_id' => $type_id]);
        }
    }

    /**
     * Вернёт имя типа категории по его ID
     * @param int $type_id
     * @return string|bool
     */
    public function getNameCategoriesType(int $type_id, string $languageCode = ENV_DEF_LANG): string|bool {
        $sql = 'SELECT name FROM ?n WHERE type_id = ?i AND language_code = ?s';
        return SafeMySQL::gi()->getOne($sql, Constants::CATEGORIES_TYPES_TABLE, $type_id, $languageCode);
    }

    /**
     * Вернёт ID типа категории по его названию
     * @param string $name
     * @return string|bool
     */
    public function getIdCategoriesTypeByName(string $name, string $languageCode = ENV_DEF_LANG): string|bool {
        $sql = 'SELECT type_id FROM ?n WHERE name = ?s AND language_code = ?s';
        return SafeMySQL::gi()->getOne($sql, Constants::CATEGORIES_TYPES_TABLE, $name, $languageCode);
    }

    /**
     * Вернёт все наборы свойств привязанные к типу категории
     * @param int $typeIds - Типы категорий
     * @return array
     */
    public function getDirectCategoriesTypeSetsData(mixed $typeIds): array {
        $typeIds = $this->normalizeIntegerIds($typeIds);
        if (empty($typeIds)) {
            return [];
        }
        return array_map('intval', SafeMySQL::gi()->getCol(
            'SELECT DISTINCT set_id FROM ?n WHERE type_id IN (?a) ORDER BY set_id',
            Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE,
            $typeIds
        ));
    }

    public function getCategoriesTypeSetsData(mixed $typeIds): array {
        $typeIds = $this->normalizeIntegerIds($typeIds);
        return $this->getDirectCategoriesTypeSetsData(array_merge($typeIds, $this->getRelatedTypeIds($typeIds, false)));
    }

    /** Check the current lineage inside the transaction that writes a content value. */
    public function hasAssignedProperty(int $typeId, int $setId, int $propertyId): bool {
        $lineage = array_merge([$typeId], $this->getRelatedTypeIds([$typeId], false, true));
        return (bool) SafeMySQL::gi()->getOne(
            'SELECT 1 FROM ?n a JOIN ?n m ON m.set_id = a.set_id
             WHERE a.type_id IN (?a) AND a.set_id = ?i AND m.property_id = ?i LIMIT 1 LOCK IN SHARE MODE',
            Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE, Constants::PROPERTY_SET_TO_PROPERTIES_TABLE,
            $lineage, $setId, $propertyId
        );
    }

    /**
     * Обновляет связи между типами категориями и наборами свойств
     * Для переданного и всех его потомков
     * @param int $type_id Идентификатор типа категории для обновления связей
     * @param int|array $set_ids Идентификаторы наборов свойств для связывания с указанным типом категории
     */
    public function updateCategoriesTypeSetsData(int $type_id, mixed $set_ids): OperationResult {
        return $this->saveTypeSets($type_id, $set_ids, false);
    }

    public function addCategoriesTypeSetsData(int $type_id, array $set_ids): OperationResult {
        return $this->saveTypeSets($type_id, $set_ids, true);
    }

    private function saveTypeSets(int $type_id, mixed $set_ids, bool $append): OperationResult {
        return ContentWriteTransaction::run(function () use ($type_id, $set_ids, $append): OperationResult {
            if (!$this->lockType($type_id)) {
                return OperationResult::validation('Тип категории не найден', ['type_id' => $type_id]);
            }
            $setIds = $this->normalizeIntegerIds($set_ids);
            if ($append) {
                $setIds = array_values(array_unique(array_merge($this->getDirectCategoriesTypeSetsData($type_id), $setIds)));
            }
            $this->replaceDirectSetLinks($type_id, $setIds);
            $affected = $this->dispatchTypeChange($type_id);
            return OperationResult::success(['type_id' => $type_id, 'set_ids' => $setIds, 'affected_type_ids' => $affected], '', 'updated');
        });
    }

    private function lockType(int $typeId): bool {
        return (bool) SafeMySQL::gi()->getOne('SELECT type_id FROM ?n WHERE type_id = ?i FOR UPDATE', Constants::CATEGORIES_TYPES_TABLE, $typeId);
    }

    private function replaceDirectSetLinks(int $typeId, array $setIds): bool {
        $db = SafeMySQL::gi();
        $current = $this->getDirectCategoriesTypeSetsData($typeId);
        $setIds = $this->normalizeIntegerIds($setIds);
        $added = array_diff($setIds, $current);
        $removed = array_diff($current, $setIds);
        if ($removed) {
            $db->query('DELETE FROM ?n WHERE type_id = ?i AND set_id IN (?a)', Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE, $typeId, $removed);
        }
        foreach ($added as $setId) {
            $db->query('INSERT INTO ?n SET type_id = ?i, set_id = ?i', Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE, $typeId, $setId);
        }
        return $added || $removed;
    }

    private function dispatchTypeChange(int $typeId): array {
        $affected = array_merge([$typeId], $this->getAllTypeChildrensIds($typeId));
        Hook::run('postUpdateCategoriesTypeSetsData', $typeId, $this->getCategoriesTypeSetsData($affected), $affected);
        return $affected;
    }

    /**
     * Удаляет связи между типами категорий и наборами свойств для указанных идентификаторов типов категорий
     * @param int|array $type_ids Идентификаторы типов категорий для удаления связей
     * @param int|array $set_ids Идентификаторы наборов
     * @return void
     */
    public function deleteCategoriesTypeSetsData(mixed $type_ids, mixed $set_ids = false): bool {
        $typeIds = $this->normalizeIntegerIds($type_ids);
        $setIds = $this->normalizeIntegerIds($set_ids);
        sort($typeIds);
        $result = ContentWriteTransaction::run(function () use ($typeIds, $setIds, $set_ids): OperationResult {
            foreach ($typeIds as $typeId) {
                if (!$this->lockType($typeId)) {
                    continue;
                }
                $current = $this->getDirectCategoriesTypeSetsData($typeId);
                $remaining = !$set_ids ? [] : array_diff($current, $setIds);
                if ($this->replaceDirectSetLinks($typeId, $remaining)) {
                    $this->dispatchTypeChange($typeId);
                }
            }
            return OperationResult::success();
        });
        return $result->isSuccess();
    }

    /**
     * Получает список идентификаторов категорий по заданным идентификаторам типов
     * @param int|array $typeIds Идентификатор типа или массив идентификаторов типов
     * @param string $languageCode Код языка в формате ISO 3166-2. По умолчанию используется значение ENV_DEF_LANG
     * @return array Массив идентификаторов категорий, соответствующих заданным типам и языку
     */
    public function getAllCategoriesByType(int|array $typeIds, $languageCode = ENV_DEF_LANG): array {
        $typeIds = $this->normalizeIntegerIds($typeIds);
        if (!$typeIds) {
            return [];
        }
        $sql = 'SELECT category_id FROM ?n WHERE type_id IN (?a)';
        $db = SafeMySQL::gi();
        return $languageCode === null
            ? $db->getCol($sql, Constants::CATEGORIES_TABLE, $typeIds)
            : $db->getCol($sql . ' AND language_code = ?s', Constants::CATEGORIES_TABLE, $typeIds, $languageCode);
    }

    /**
     * Получает данные, связывающие категории, наборы свойств и страниц на основе заданных идентификаторов наборов свойств
     * @param array  $setIds Массив идентификаторов наборов свойств (set_id)
     * @param string $languageCode Код языка в формате ISO 3166-2. По умолчанию используется значение ENV_DEF_LANG
     * @return array Массив ассоциативных массивов с ключами 'category_id', 'set_id' и 'page_id'
     *               Каждая запись представляет связь между категорией, набором свойств и сущностью
     *               Если у категории нет связанных сущностей, 'page_id' может быть null
     */
    public function getCategorySetPageData(array $setIds, string $languageCode = ENV_DEF_LANG): array {
        $setIds = $this->normalizeIntegerIds($setIds);
        if (empty($setIds)) {
            return [];
        }

        $effectiveTypeIds = [];
        foreach ($setIds as $setId) {
            foreach ($this->getCategoryTypeIdsBySet($setId) as $typeId) {
                $effectiveTypeIds[$typeId] = $typeId;
            }
        }
        if (empty($effectiveTypeIds)) {
            return [];
        }

        $categories = SafeMySQL::gi()->getAll(
            'SELECT category_id, type_id FROM ?n WHERE type_id IN (?a) AND language_code = ?s ORDER BY category_id',
            Constants::CATEGORIES_TABLE,
            array_values($effectiveTypeIds),
            $languageCode
        );
        if (empty($categories)) {
            return [];
        }

        $categoryIds = array_values(array_unique(array_map(
            static fn(array $category): int => (int) ($category['category_id'] ?? 0),
            $categories
        )));
        $pageRows = !empty($categoryIds)
            ? SafeMySQL::gi()->getAll(
                'SELECT category_id, page_id FROM ?n WHERE category_id IN (?a) ORDER BY category_id, page_id',
                Constants::PAGES_TABLE,
                $categoryIds
            )
            : [];

        $pagesByCategory = [];
        foreach ($pageRows as $pageRow) {
            $categoryId = (int) ($pageRow['category_id'] ?? 0);
            $pageId = (int) ($pageRow['page_id'] ?? 0);
            if ($categoryId > 0 && $pageId > 0) {
                $pagesByCategory[$categoryId][] = $pageId;
            }
        }

        $effectiveSetsByType = [];
        $result = [];
        foreach ($categories as $category) {
            $categoryId = (int) ($category['category_id'] ?? 0);
            $typeId = (int) ($category['type_id'] ?? 0);
            if ($categoryId <= 0 || $typeId <= 0) {
                continue;
            }

            if (!isset($effectiveSetsByType[$typeId])) {
                $effectiveSetsByType[$typeId] = array_flip($this->getCategoriesTypeSetsData($typeId));
            }
            $matchedSetIds = [];
            foreach ($setIds as $setId) {
                if (isset($effectiveSetsByType[$typeId][$setId])) {
                    $matchedSetIds[] = $setId;
                }
            }
            if (empty($matchedSetIds)) {
                continue;
            }

            foreach ($matchedSetIds as $setId) {
                if (!empty($pagesByCategory[$categoryId])) {
                    foreach ($pagesByCategory[$categoryId] as $pageId) {
                        $result[] = ['category_id' => $categoryId, 'set_id' => $setId, 'page_id' => $pageId];
                    }
                    continue;
                }
                $result[] = ['category_id' => $categoryId, 'set_id' => $setId, 'page_id' => null];
            }
        }

        return $result;
    }

    /**
     * Находит все типы категорий, которые используют указанный набор свойств
     */
    public function getCategoryTypeIdsBySet(int $setId): array {
        $directTypeIds = array_values(array_unique(array_map(
            'intval',
            SafeMySQL::gi()->getCol(
                "SELECT type_id FROM ?n WHERE set_id = ?i",
                Constants::CATEGORY_TYPE_TO_PROPERTY_SET_TABLE,
                $setId
            )
        )));
        if (empty($directTypeIds)) {
            return [];
        }

        return array_merge($directTypeIds, $this->getRelatedTypeIds($directTypeIds, true));
    }

    private function normalizeIntegerIds(mixed $ids): array {
        if (!is_array($ids)) {
            $ids = [$ids];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn(int $id): bool => $id > 0
        )));
    }
}
