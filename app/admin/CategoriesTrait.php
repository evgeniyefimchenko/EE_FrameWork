<?php

/**
 * Евгений Ефимченко, efimchenko.com
 * Обеспечивает функциональность админ-панели
 * /app/admin/CategoriesTrait.php
 * @ee-align 257 | @ee-flow 11>3>8
 */

namespace app\admin;

use classes\system\SysClass;
use classes\system\StorageCategoryService;
use classes\system\Plugins;
use classes\helpers\ClassNotifications;
use classes\system\Constants;
use classes\system\EntityTranslationService;
use classes\system\AdminCategoryGroups;
use classes\system\AccessPolicy;
use classes\system\OperationResult;

/**
 * Функции работы с категориями
 */
trait CategoriesTrait {

    /**
     * Список категорий
     */
    public function categories() {
        $this->access = [Constants::ADMIN, Constants::MODERATOR];
        if (!SysClass::getAccessUser($this->logged_in, $this->access)) {
            SysClass::handleRedirect(200, '/show_login_form?return=admin/categories');
        }
        $requestedLanguage = is_string($_GET['language_code'] ?? null) ? $_GET['language_code'] : '';
        $currentContentLanguageCode = ee_get_default_content_lang_code($requestedLanguage ?: (string) \classes\system\Session::get('admin_categories_lang'));
        \classes\system\Session::set('admin_categories_lang', $currentContentLanguageCode);
        /* view */
        $this->getStandardViews();
        $categories_table = $this->getCategoriesDataTable([], $currentContentLanguageCode);
        $this->view->set('canManageGroups', $this->canAccess(AccessPolicy::roles('catalog.groups.write')));
        $this->view->set('categories_table', $categories_table);
        $this->view->set('availableContentLanguageCodes', ee_get_content_lang_codes());
        $this->view->set('currentContentLanguageCode', $currentContentLanguageCode);
        $this->view->set('defaultContentLanguageCode', ee_get_default_content_lang_code());
        $this->view->set('body_view', $this->view->read('v_categories'));
        $this->html = $this->view->read('v_dashboard');
        $this->parameters_layout["layout_content"] = $this->html;
        $this->parameters_layout["layout"] = 'dashboard';
        $this->parameters_layout["add_script"] .= '<script src="' . $this->getPathController() . '/js/edit_categories.js" type="text/javascript" /></script>';
        $categoriesTitle = (string) ($this->lang['sys.categories'] ?? 'Categories');
        $this->parameters_layout["title"] = ENV_SITE_NAME . ' - ' . $categoriesTitle;
        $this->parameters_layout["description"] = ENV_SITE_DESCRIPTION . ' - ' . $categoriesTitle;
        $this->parameters_layout["canonical_href"] = ENV_URL_SITE . '/admin';
        $this->parameters_layout["keywords"] = SysClass::getKeywordsFromText($this->html);
        $this->showLayout($this->parameters_layout);
    }

    public function category_group(): void {
        if (!$this->requireCapability('catalog.groups.write', ['return' => 'admin/categories'])) {
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            return;
        }
        if (!$this->requireCsrfRequest(['redirect' => '/admin/categories'])) {
            return;
        }
        $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
        $groupId = filter_var($_POST['group_id'] ?? null, FILTER_VALIDATE_INT);
        $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
        $operation = $_POST['operation'] ?? '';
        $result = match (true) {
            $operation === 'create' => AdminCategoryGroups::saveName($name),
            $operation === 'rename' && $groupId > 0 => AdminCategoryGroups::saveName($name, $groupId),
            $operation === 'remove' && $groupId > 0 => AdminCategoryGroups::remove($groupId),
            $operation === 'assign' && $categoryId > 0 && $groupId !== false && $groupId >= 0 => AdminCategoryGroups::assign($categoryId, $groupId),
            default => OperationResult::validation($this->lang['sys.category_group_invalid']),
        };
        $this->notifyOperationResult($result, ['success_message' => $this->lang['sys.saved']]);
        $language = ee_get_default_content_lang_code(is_string($_POST['language_code'] ?? null) ? $_POST['language_code'] : '');
        $returnGroup = filter_var($_POST['return_group'] ?? null, FILTER_VALIDATE_INT);
        if ($operation === 'create' && $result->isSuccess()) {
            $returnGroup = $result->getId();
        } elseif ($operation === 'remove' && $result->isSuccess() && $returnGroup === $groupId) {
            $returnGroup = false;
        }
        $query = ['language_code' => $language];
        if ($returnGroup !== false && $returnGroup >= 0) {
            $query['group'] = $returnGroup;
        }
        SysClass::handleRedirect(302, '/admin/categories?' . http_build_query($query));
    }

    /**
     * Добавить или редактировать категорию
     * @param array $params
     * @return void
     */
    public function category_edit($params = []) {
        $this->access = [Constants::ADMIN, Constants::MODERATOR];
        if (!SysClass::getAccessUser($this->logged_in, $this->access)) {
            SysClass::handleRedirect(200, '/show_login_form?return=admin/categories');
            exit();
        }
        $defaultData = [
            'category_id' => 0,
            'type_id' => 0,
            'title' => '',
            'description' => '',
            'short_description' => '',
            'parent_id' => 0,
            'status' => 'active', // Устанавливаем активный по умолчанию для формы
            'created_at' => '',
            'updated_at' => '',
            'parent_title' => '',
            'type_name' => '',
            'pages_count' => '',
            'category_path' => '',
            'category_path_text' => '',
        ];
        $categoryId = 0;
        if (in_array('id', $params)) {
            $keyId = array_search('id', $params);
            if ($keyId !== false && isset($params[$keyId + 1])) {
                $categoryId = filter_var($params[$keyId + 1], FILTER_VALIDATE_INT);
            }
        }
        if (!$categoryId)
            $categoryId = 0;
        $newEntity = empty($categoryId);
        $this->loadModel('m_categories_types');
        $this->loadModel('m_categories');
        $postData = SysClass::ee_cleanArray($_POST);
        $requestedLanguageCode = strtoupper(trim((string) ($_GET['language_code'] ?? '')));
        $translationSourceId = (int) ($_GET['translation_of'] ?? ($postData['translation_source_id'] ?? 0));
        $storageCategory = $newEntity
            ? (($postData['preset'] ?? $_GET['preset'] ?? '') === 'storage' || in_array($translationSourceId, StorageCategoryService::rootIds(), true))
            : in_array($categoryId, StorageCategoryService::rootIds(), true);
        $entityLanguageCode = $categoryId > 0
            ? strtoupper((string) (\classes\plugins\SafeMySQL::gi()->getOne(
                'SELECT language_code FROM ?n WHERE category_id = ?i LIMIT 1',
                Constants::CATEGORIES_TABLE,
                $categoryId
            ) ?: ''))
            : '';
        $defaultContentLanguageCode = ee_get_default_content_lang_code((string) (\classes\system\Session::get('admin_categories_lang') ?: ''));
        $languageCode = strtoupper(trim((string)($postData['language_code'] ?? ($requestedLanguageCode ?: ($entityLanguageCode ?: $defaultContentLanguageCode)))));
        if ($languageCode === '') {
            $languageCode = $entityLanguageCode !== '' ? $entityLanguageCode : $defaultContentLanguageCode;
        }
        $languageCode = ee_get_default_content_lang_code($languageCode);
        \classes\system\Session::set('admin_categories_lang', $languageCode);
        if (!empty($postData) && $languageCode !== '') {
            $postData['language_code'] = $languageCode;
        }
        if ($newEntity && $translationSourceId > 0 && empty($postData)) {
            $draftPayload = $this->prepareCategoryTranslationDraft($translationSourceId, $languageCode ?: ee_get_default_content_lang_code());
            if (!empty($draftPayload['redirect'])) {
                SysClass::handleRedirect(200, $draftPayload['redirect']);
                return;
            }
            if (!empty($draftPayload['warning']) && !empty($this->logged_in)) {
                ClassNotifications::addNotificationUser($this->logged_in, [
                    'text' => $draftPayload['warning'],
                    'status' => 'warning',
                ]);
            }
            if (!empty($draftPayload['categoryData']) && is_array($draftPayload['categoryData'])) {
                $defaultData = array_merge($defaultData, $draftPayload['categoryData']);
            }
        }
        if ($storageCategory && $newEntity) {
            $defaultData['title'] = $defaultData['title'] ?: $this->lang['sys.storage_category'];
            $defaultData['status'] = 'hidden';
            $defaultData['search_enabled'] = 0;
            $defaultData['search_scope_mask'] = 0;
        }
        if (!empty($postData) && isset($postData['title'])) {
            if ($storageCategory && !$this->requireCsrfRequest(['redirect' => '/admin/categories'])) {
                return;
            }
            $wasNewEntity = $newEntity;
            if (!$newEntity) {
                $postData['category_id'] = $categoryId;
            }
            if (isset($postData['description'])) {
                $postData['description'] = \classes\system\FileSystem::extractBase64Images($postData['description']);
            }
            $saveResult = $this->notifyOperationResult(
                $storageCategory && $newEntity
                    ? $this->models['m_categories']->createStorageCategory($postData, $languageCode)
                    : $this->models['m_categories']->updateCategoryData($postData, $languageCode),
                [
                    'success_message' => $this->lang['sys.saved'] ?? 'Категория сохранена',
                    'default_error_message' => 'Ошибка сохранения категории',
                ]
            );
            if ($saveResult->isSuccess()) {
                $categoryId = $saveResult->getId();
                if ($translationSourceId > 0 && $newEntity && $categoryId > 0 && $categoryId !== $translationSourceId) {
                    EntityTranslationService::linkEntityToSource('category', (int) $categoryId, $translationSourceId);
                    EntityTranslationService::duplicatePropertyValuesFromSource(
                        'category',
                        $translationSourceId,
                        (int) $categoryId,
                        EntityTranslationService::getEntityLanguageCode('category', $translationSourceId),
                        EntityTranslationService::getEntityLanguageCode('category', (int) $categoryId)
                    );
                }
                $this->saveFileProperty($postData);
                if (isset($postData['property_data']) && is_array($postData['property_data']) && !empty($postData['property_data_changed'])) {
                    $this->processPropertyData($postData['property_data'], $languageCode);
                }
                if ($storageCategory && $wasNewEntity) {
                    SysClass::handleRedirect(302, '/admin/category_edit/id/' . $categoryId . '?language_code=' . rawurlencode($languageCode) . '&tabs[]=property_sets-tab');
                    return;
                }
                $this->processPostParams($postData, $wasNewEntity, $categoryId);
                $newEntity = false;
            }
        }
        $getCategoryData = ($categoryId > 0 ? $this->models['m_categories']->getCategoryData($categoryId, $languageCode ?: ee_get_default_content_lang_code()) : null) ?: $defaultData;
        if (empty($this->models['m_categories'])) {
            $this->loadModel('m_categories');
        }
        if (empty($this->models['m_categories_types'])) {
            $this->loadModel('m_categories_types');
        }
        $categories_tree = $this->models['m_categories']->getCategoriesTree($categoryId, null, null, $languageCode ?: ee_get_default_content_lang_code());
        $fullCategoriesTree = $this->models['m_categories']->getCategoriesTree(null, null, null, $languageCode ?: ee_get_default_content_lang_code());
        $categoryPages = ($categoryId > 0) ? $this->models['m_categories']->getCategoryPages($categoryId, $languageCode ?: ee_get_default_content_lang_code()) : [];
        $currentTypeId = $getCategoryData['type_id'] ?? 0;
        $parentCategoryId = $getCategoryData['parent_id'] ?? 0;
        $getCategoriesTypeSets = ($currentTypeId > 0) ? $this->models['m_categories_types']->getCategoriesTypeSetsData($currentTypeId) : [];
        $getAllTypes = [];
        if ($parentCategoryId > 0) {
            $parentTypeId = $this->models['m_categories']->getCategoryTypeId($parentCategoryId, $languageCode ?: ee_get_default_content_lang_code());
            if (method_exists($this->models['m_categories_types'], 'getAllTypes')) {
                $getAllTypes = $this->models['m_categories_types']->getAllTypes(false, false, $parentTypeId, $languageCode ?: ee_get_default_content_lang_code());
            }
        } else {
            if (method_exists($this->models['m_categories_types'], 'getAllTypes')) {
                $getAllTypes = $this->models['m_categories_types']->getAllTypes(false, false, null, $languageCode ?: ee_get_default_content_lang_code());
            }
        }
        $getCategoriesTypeSetsData = [];
        if (!empty($getCategoriesTypeSets) && $categoryId > 0) {
            $getCategoriesTypeSetsData = $this->formattingEntityProperties($getCategoriesTypeSets, $categoryId, 'category', $getCategoryData['title'] ?? '', $languageCode ?: ee_get_default_content_lang_code());
        }
        $contentLanguageCodes = ee_get_content_lang_codes();
        $translationUi = (int) $categoryId > 0
            ? $this->buildCategoryTranslationUi((int) $categoryId, $languageCode ?: ee_get_default_content_lang_code(), $contentLanguageCodes)
            : $this->buildCategoryTranslationDraftUi($translationSourceId, $languageCode ?: ee_get_default_content_lang_code(), $contentLanguageCodes);
        $this->view->set('categoryData', $getCategoryData);
        $this->view->set('storageCategory', $storageCategory);
        $this->view->set('categories_tree', $categories_tree);
        $this->view->set('fullCategoriesTree', $fullCategoriesTree);
        $this->view->set('categoryPages', $categoryPages);
        $this->view->set('categoriesTypeSetsData', $getCategoriesTypeSetsData);
        $this->view->set('allType', $getAllTypes);
        $this->view->set('contentLanguageCodes', $contentLanguageCodes);
        $this->view->set('currentLanguageCode', $languageCode ?: ee_get_default_content_lang_code());
        $this->view->set('languageSwitchBaseUrl', '/admin/category_edit/id/' . (int) $categoryId);
        $this->view->set('translationUi', $translationUi);
        $this->view->set('translationSourceId', $translationSourceId);
        $this->getStandardViews();
        $this->view->set('body_view', $this->view->read('v_edit_category'));
        $this->html = $this->view->read('v_dashboard');
        $this->parameters_layout["layout_content"] = $this->html;
        $this->parameters_layout["layout"] = 'dashboard';
        $this->addEditorToLayout();
        $this->parameters_layout['lang_packages'][] = 'properties';
        $this->parameters_layout["add_script"] .= '<script src="' . $this->getPathController() . '/js/func_properties.js" type="text/javascript" /></script>';
        $this->parameters_layout["add_script"] .= '<script src="' . $this->getPathController() . '/js/edit_categories.js" type="text/javascript" /></script>';
        $this->parameters_layout["title"] = !empty($getCategoryData['title'])
            ? (((string) ($this->lang['sys.category_edit'] ?? 'Edit category')) . ': ' . (string) $getCategoryData['title'])
            : ((string) ($this->lang['sys.category_add'] ?? 'Create category'));
        $this->showLayout($this->parameters_layout);
    }

    /**
     * AJAX
     * Получение возможного набора типов категорий
     * для отображения в карточке категории при смене родителя     
     */
    public function getTypeCategory(array $params = []) {
        $is_ajax = SysClass::isAjaxRequestFromSameSite();
        if ($is_ajax && empty($params)) {
            $this->access = [Constants::ADMIN, Constants::MODERATOR];
            if (!SysClass::getAccessUser($this->logged_in, $this->access)) {
                SysClass::handleRedirect();
                exit();
            }
            $this->loadModel('m_categories');
            $this->loadModel('m_categories_types');
            $postData = SysClass::ee_cleanArray($_POST);
            $entityLanguageCode = !empty($postData['category_id'])
                ? strtoupper((string) (\classes\plugins\SafeMySQL::gi()->getOne(
                    'SELECT language_code FROM ?n WHERE category_id = ?i LIMIT 1',
                    Constants::CATEGORIES_TABLE,
                    (int) $postData['category_id']
                ) ?: ''))
                : '';
            $languageCode = strtoupper(trim((string)($postData['language_code'] ?? ($entityLanguageCode ?: $this->getAdminUiLanguageCode()))));
            if (!empty($postData['parent_id'])) {
                $typeId = $this->models['m_categories']->getCategoryTypeId((int) $postData['parent_id'], $languageCode);
                $oldTypeId = $this->models['m_categories']->getCategoryTypeId((int) $postData['category_id'], $languageCode);
                $getAllTypes = $this->models['m_categories_types']->getAllTypes(false, false, $typeId, $languageCode);
            } else {
                $getAllTypes = $this->models['m_categories_types']->getAllTypes(false, false, null, $languageCode);
                $postData['parent_id'] = 0;
                $typeId = 0;
            }
            if (isset($getAllTypes[0])) {
                $selectedId = $getAllTypes[0]['type_id'];
            } else {
                $selectedId = null;
            }
            echo json_encode(['html' => Plugins::showTypeCategogyForSelect($getAllTypes, $selectedId),
                'parent_type_id' => $typeId,
                'parent_id' => $postData['parent_id'],
                'all_types' => $getAllTypes]);
        }
        die;
    }

    /**
     * AJAX
     * Получение набора свойств категории
     * для отображения в карточке категории при смене родителя     
     */
    public function getCategoriesType(array $params = []): void {
        $is_ajax = SysClass::isAjaxRequestFromSameSite();
        if ($is_ajax && empty($params)) {
            $this->access = [Constants::ADMIN, Constants::MODERATOR];
            if (!SysClass::getAccessUser($this->logged_in, $this->access)) {
                SysClass::handleRedirect();
                exit();
            }
            $postData = SysClass::ee_cleanArray($_POST);
            $entityLanguageCode = !empty($postData['category_id'])
                ? strtoupper((string) (\classes\plugins\SafeMySQL::gi()->getOne(
                    'SELECT language_code FROM ?n WHERE category_id = ?i LIMIT 1',
                    Constants::CATEGORIES_TABLE,
                    (int) $postData['category_id']
                ) ?: ''))
                : '';
            $languageCode = strtoupper(trim((string)($postData['language_code'] ?? ($entityLanguageCode ?: $this->getAdminUiLanguageCode()))));
            $this->loadModel('m_categories_types');
            $getCategoriesTypeSets = $this->models['m_categories_types']->getCategoriesTypeSetsData($postData['type_id']);
            $categoryId = $postData['category_id'];
            $getCategoriesTypeSetsData = $this->formattingEntityProperties($getCategoriesTypeSets, $categoryId, 'category', $postData['title'], $languageCode);
            echo json_encode(['html' => Plugins::renderPropertiesSetsAccordion($getCategoriesTypeSetsData, $categoryId),
                'get_categories_type_sets' => $getCategoriesTypeSets, 'category_id' => $categoryId]);
        }
        die;
    }

    /**
     * Удаление категории
     * @param array $params
     * @return void
     */
    public function category_delete($params = []) {
        $this->access = [Constants::ADMIN, Constants::MODERATOR];
        if (!SysClass::getAccessUser($this->logged_in, $this->access)) {
            SysClass::handleRedirect();
            exit();
        }
        if (!$this->requireCsrfRequest([
            'initiator' => __METHOD__,
            'redirect' => '/admin/categories',
        ])) {
            return;
        }
        $categoryId = 0;
        if (in_array('id', $params)) {
            $keyId = array_search('id', $params);
            if ($keyId !== false && isset($params[$keyId + 1])) {
                $categoryId = filter_var($params[$keyId + 1], FILTER_VALIDATE_INT);
            }
        }
        if ($categoryId > 0) {
            $this->loadModel('m_categories');
            if (empty($this->models['m_categories'])) {
                ClassNotifications::addNotificationUser($this->logged_in, ['text' => 'Ошибка загрузки модели категорий', 'status' => 'danger']);
            } else {
                $this->notifyOperationResult(
                    $this->models['m_categories']->deleteCategory($categoryId),
                    [
                        'success_message' => $this->lang['sys.removed'] ?? 'Категория успешно удалена',
                        'default_error_message' => 'Произошла ошибка при удалении категории',
                    ]
                );
            }
        } else {
            ClassNotifications::addNotificationUser($this->logged_in, ['text' => 'Некорректный или отсутствующий ID категории', 'status' => 'warning']);
        }
        SysClass::handleRedirect(200, ENV_URL_SITE . '/admin/categories');
    }

    /**
     * Быстро включает участие в поиске для категории и всей её ветки.
     */
    public function category_search_branch_enable(array $params = []): void {
        $this->toggleCategorySearchBranchFromList($params, true);
    }

    /**
     * Быстро выключает участие в поиске для категории и всей её ветки.
     */
    public function category_search_branch_disable(array $params = []): void {
        $this->toggleCategorySearchBranchFromList($params, false);
    }

    /**
     * Вернёт таблицу категоий
     */
    public function getCategoriesDataTable(array $params = [], ?string $contentLanguageCode = null): string {
        $this->access = [Constants::ADMIN, Constants::MODERATOR];
        if (!SysClass::getAccessUser($this->logged_in, $this->access)) {
            SysClass::handleRedirect();
            exit();
        }
        $this->loadModel('m_categories');
        $tableAjax = $contentLanguageCode === null && SysClass::isAjaxRequestFromSameSite();
        $input = $tableAjax && $_POST ? $_POST : $_GET;
        $requestedLanguage = is_string($_GET['language_code'] ?? null) ? $_GET['language_code'] : '';
        $languageCode = ee_get_default_content_lang_code((string) ($contentLanguageCode ?: $requestedLanguage ?: \classes\system\Session::get('admin_categories_lang')));
        $groups = AdminCategoryGroups::names();
        $selectedGroup = filter_var($_GET['group'] ?? null, FILTER_VALIDATE_INT);
        $selectedGroup = $selectedGroup === 0 || isset($groups[$selectedGroup]) ? $selectedGroup : null;
        $data_table = [
            'list' => [
                'history' => true,
                'method' => 'get',
                'title' => $this->lang['sys.categories'] ?? 'Категории',
                'primary_filters' => ['title', 'status', 'search_enabled'],
                'query' => ['language_code' => $languageCode, 'group' => $selectedGroup],
                'action' => '/admin/categories',
            ],
            'columns' => [
                [
                    'field' => 'category_id',
                    'title' => 'ID',
                    'sorted' => 'ASC',
                    'sort_field' => 'c.category_id',
                    'default_sort' => true,
                    'filterable' => false,
                    'width' => 5,
                    'align' => 'center'
                ], [
                    'field' => 'title',
                    'sort_field' => 'c.title',
                    'title' => $this->lang['sys.name'],
                    'sorted' => 'ASC',
                    'filterable' => true
                ], [
                    'field' => 'parent_id',
                    'sort_field' => 'p.title',
                    'title' => $this->lang['sys.parent'],
                    'sorted' => 'ASC',
                    'filterable' => true
                ], [
                    'field' => 'type_id',
                    'sort_field' => 't.name',
                    'title' => $this->lang['sys.type'],
                    'sorted' => 'ASC',
                    'filterable' => true
                ], [
                    'field' => 'status',
                    'sort_field' => 'c.status',
                    'title' => $this->lang['sys.status'],
                    'sorted' => 'ASC',
                    'filterable' => true,
                ], [
                    'field' => 'children',
                    'title' => $this->lang['sys.pages'],
                    'sorted' => false,
                    'filterable' => false
                ], [
                    'field' => 'created_at',
                    'sort_field' => 'c.created_at',
                    'title' => $this->lang['sys.date_create'],
                    'sorted' => 'ASC',
                    'filterable' => true
                ], [
                    'field' => 'updated_at',
                    'sort_field' => 'c.updated_at',
                    'title' => $this->lang['sys.date_update'],
                    'sorted' => 'ASC',
                    'filterable' => true
                ], [
                    'field' => 'search_state',
                    'title' => $this->lang['sys.search.title'] ?? 'Поиск',
                    'sorted' => false,
                    'filterable' => true,
                    'filter_field' => 'search_enabled',
                    'raw' => true
                ], [
                    'field' => 'language_code',
                    'sort_field' => 'c.language_code',
                    'title' => $this->lang['sys.language'],
                    'sorted' => 'ASC',
                    'filterable' => false,
                    'width' => 6,
                    'align' => 'center'
                ], [
                    'field' => 'translations',
                    'title' => $this->lang['sys.translations'] ?? 'Переводы',
                    'sorted' => false,
                    'filterable' => false,
                    'raw' => true
                ], [
                    'field' => 'actions',
                    'title' => $this->lang['sys.action'],
                    'sorted' => false,
                    'filterable' => false,
                    'width' => 16,
                    'align' => 'center'
                ],
            ]
        ];
        if ($groups) {
            array_splice($data_table['columns'], 2, 0, [[
                'field' => 'admin_group', 'title' => $this->lang['sys.category_group'],
                'sorted' => false, 'filterable' => false,
            ]]);
        }
        $statusLabels = [];
        foreach (Constants::ALL_STATUS as $key => $label) {
            $statusLabels[$key] = $this->lang['sys.' . $label] ?? $key;
        }
        $filters = [
            'title' => [
                'type' => 'text',
                'id' => "title",
                'sql_field' => 'c.title',
                'value' => '',
                'label' => $this->lang['sys.name']
            ],
            'parent_id' => [
                'type' => 'select',
                'id' => "parent_id",
                'sql_field' => 'c.parent_id',
                'null_value' => '0',
                'value' => [],
                'label' => 'Родительская категория',
                'help_text' => 'Показывает только дочерние категории выбранного родителя.'
            ],
            'type_id' => [
                'type' => 'select',
                'id' => "type_id",
                'sql_field' => 'c.type_id',
                'value' => [],
                'label' => $this->lang['sys.type'],
                'options' => [],
                'multiple' => true,
                'ignore_values' => ['0', 0, ''],
                'help_text' => 'Если ничего не выбрано, показываются категории всех типов.'
            ],
            'search_enabled' => [
                'type' => 'select',
                'id' => 'search_enabled',
                'sql_field' => 'c.search_enabled',
                'value' => '',
                'label' => $this->lang['sys.search.title'] ?? 'Поиск',
                'options' => [
                    ['value' => '', 'label' => $this->lang['sys.any'] ?? 'Any'],
                    ['value' => 1, 'label' => $this->lang['sys.yes'] ?? 'Да'],
                    ['value' => 0, 'label' => $this->lang['sys.no'] ?? 'Нет'],
                ],
            ],
            'status' => [
                'type' => 'select',
                'id' => 'status',
                'sql_field' => 'c.status',
                'value' => '',
                'label' => $this->lang['sys.status'],
                'options' => [
                    ['value' => '', 'label' => $this->lang['sys.any'] ?? 'Все'],
                    ...array_map(static fn($key, $label) => ['value' => $key, 'label' => $label], array_keys($statusLabels), $statusLabels),
                ],
            ],
            'created_at' => [
                'type' => 'date',
                'id' => "created_at",
                'sql_field' => 'c.created_at',
                'value' => '',
                'label' => $this->lang['sys.date_create']
            ],
            'updated_at' => [
                'type' => 'date',
                'id' => "updated_at",
                'sql_field' => 'c.updated_at',
                'value' => '',
                'label' => $this->lang['sys.date_update']
            ],
        ];
        $this->loadModel('m_categories_types');
        $filters['parent_id']['options'] = [
            ['value' => '', 'label' => $this->lang['sys.any'] ?? 'Any'],
            ['value' => 0, 'label' => $this->lang['sys.without_parent'] ?? 'Без родителя'],
        ];
        $allCategories = $this->models['m_categories']->getAllCategories(false, ['category_id', 'title'], $languageCode);
        foreach ($allCategories as $parentCategory) {
            $filters['parent_id']['options'][] = [
                'value' => (int) ($parentCategory['category_id'] ?? 0),
                'label' => (string) ($parentCategory['title'] ?? ''),
            ];
        }
        foreach ($this->models['m_categories_types']->getAllTypes(null, true, null, $languageCode) as $item) {
            $filters['type_id']['options'][] = ['value' => $item['type_id'], 'label' => $item['name']];
        }
        [$listParams, $filters, $selectedSorting] = Plugins::ee_showTablePrepareParams($input, $data_table['columns'], $filters, 'category_table');
        if (!$tableAjax) {
            $this->view->set('categoryGroups', $groups);
            $this->view->set('selectedCategoryGroup', $selectedGroup);
            $this->view->set('groupCategoryChoices', $allCategories);
        }
        $condition = AdminCategoryGroups::listCondition($selectedGroup, 'c');
        $where = implode(' AND ', array_filter([$listParams['where'], $condition]));
        $category_array = $this->models['m_categories']->getAdminCategoriesList(
            $listParams['order'], $where, $listParams['page'], $listParams['limit'], $languageCode
        );
        $categoryIds = array_values(array_filter(array_map(static fn(array $item): int => (int) ($item['category_id'] ?? 0), $category_array['data'])));
        $assignments = $groups ? AdminCategoryGroups::assignments($categoryIds) : [];
        $translationsByCategoryId = EntityTranslationService::getTranslationsByEntityIds('category', $categoryIds);
        $availableLanguageCodes = ee_get_content_lang_codes();
        foreach ($category_array['data'] as $item) {
            $data_table['rows'][] = [
                'category_id' => $item['category_id'],
                'title' => $item['title'],
                'admin_group' => $groups[$assignments[$item['category_id']] ?? 0] ?? $this->lang['sys.category_group_none'],
                'parent_id' => $item['parent_title'] ?? ($this->lang['sys.without_parent'] ?? 'Без родителя'),
                'type_id' => $item['type_name'],
                'status' => $statusLabels[$item['status']] ?? $item['status'],
                'children' => $item['pages_count'],
                'search_state' => $this->renderCategorySearchStateCell($item),
                'language_code' => strtoupper((string) ($item['language_code'] ?? $languageCode)),
                'translations' => $this->renderCategoryTranslationBadges(
                    (int) $item['category_id'],
                    $translationsByCategoryId[(int) $item['category_id']] ?? [],
                    $availableLanguageCodes
                ),
                'created_at' => date('d.m.Y', strtotime($item['created_at'])),
                'updated_at' => $item['updated_at'] ? date('d.m.Y', strtotime($item['updated_at'])) : '',
                'actions' => '<a href="/admin/category_edit/id/' . $item['category_id'] . '?language_code=' . rawurlencode((string) ($item['language_code'] ?? $languageCode)) . '"'
                . 'class="btn btn-primary me-2" data-bs-toggle="tooltip" data-bs-placement="top" title="' . $this->lang['sys.edit'] . '"><i class="fas fa-edit"></i></a>'
                . (
                    !empty($item['search_enabled'])
                    ? '<a href="' . htmlspecialchars($this->withCsrfUrl('/admin/category_search_branch_disable/id/' . $item['category_id'] . '?language_code=' . rawurlencode((string) ($item['language_code'] ?? $languageCode))), ENT_QUOTES, 'UTF-8') . '" onclick="return confirm(\'' . htmlspecialchars((string) ($this->lang['sys.search_branch_disable_confirm'] ?? 'Отключить поиск для всей ветки категории?'), ENT_QUOTES) . '\');" '
                    . 'class="btn btn-warning me-2" data-bs-toggle="tooltip" data-bs-placement="top" title="' . htmlspecialchars((string) ($this->lang['sys.search_branch_disable'] ?? 'Отключить поиск для ветки'), ENT_QUOTES, 'UTF-8') . '"><i class="fas fa-magnifying-glass-minus"></i></a>'
                    : '<a href="' . htmlspecialchars($this->withCsrfUrl('/admin/category_search_branch_enable/id/' . $item['category_id'] . '?language_code=' . rawurlencode((string) ($item['language_code'] ?? $languageCode))), ENT_QUOTES, 'UTF-8') . '" onclick="return confirm(\'' . htmlspecialchars((string) ($this->lang['sys.search_branch_enable_confirm'] ?? 'Включить поиск для всей ветки категории?'), ENT_QUOTES) . '\');" '
                    . 'class="btn btn-success me-2" data-bs-toggle="tooltip" data-bs-placement="top" title="' . htmlspecialchars((string) ($this->lang['sys.search_branch_enable'] ?? 'Включить поиск для ветки'), ENT_QUOTES, 'UTF-8') . '"><i class="fas fa-magnifying-glass"></i></a>'
                )
                . '<a href="' . htmlspecialchars($this->withCsrfUrl('/admin/category_delete/id/' . $item['category_id']), ENT_QUOTES, 'UTF-8') . '" onclick="return confirm(\'' . $this->lang['sys.delete'] . '?\');" '
                . 'class="btn btn-danger me-2" data-bs-toggle="tooltip" data-bs-placement="top" title="' . $this->lang['sys.delete'] . '"><i class="fas fa-trash"></i></a>'
            ];
        }
        $data_table['total_rows'] = $category_array['total_count'];
        $callback = 'getCategoriesDataTable?' . http_build_query(['language_code' => $languageCode, 'group' => $selectedGroup]);
        $table = Plugins::ee_show_table('category_table', $data_table, $callback, $filters, $category_array['page'], $listParams['limit'], $selectedSorting);
        if ($tableAjax) {
            echo $table;
            die;
        }
        return $table;
    }

    private function prepareCategoryTranslationDraft(int $sourceCategoryId, string $targetLanguageCode): array {
        $targetLanguageCode = ee_get_default_content_lang_code($targetLanguageCode);
        $sourceCategoryRow = EntityTranslationService::getEntityRow('category', $sourceCategoryId);
        if (!is_array($sourceCategoryRow) || empty($sourceCategoryRow['category_id'])) {
            return [];
        }

        $sourceLanguageCode = ee_get_default_content_lang_code((string) ($sourceCategoryRow['language_code'] ?? ''));
        if ($targetLanguageCode === '') {
            $targetLanguageCode = $sourceLanguageCode;
        }

        $existingTargetId = EntityTranslationService::getTranslatedEntityId('category', $sourceCategoryId, $targetLanguageCode);
        if ($existingTargetId !== null) {
            return [
                'redirect' => '/admin/category_edit/id/' . $existingTargetId . '?language_code=' . rawurlencode($targetLanguageCode),
            ];
        }

        $parentId = (int) ($sourceCategoryRow['parent_id'] ?? 0);
        $warning = '';
        if ($parentId > 0 && $sourceLanguageCode !== $targetLanguageCode) {
            $translatedParentId = EntityTranslationService::getTranslatedEntityId('category', $parentId, $targetLanguageCode);
            if ($translatedParentId !== null) {
                $parentId = $translatedParentId;
            } else {
                return [
                    'redirect' => '/admin/category_edit/id/' . $parentId . '?language_code=' . rawurlencode($targetLanguageCode),
                ];
            }
        }

        return [
            'warning' => $warning,
            'categoryData' => [
                'category_id' => 0,
                'type_id' => (int) ($sourceCategoryRow['type_id'] ?? 0),
                'title' => (string) ($sourceCategoryRow['title'] ?? ''),
                'description' => (string) ($sourceCategoryRow['description'] ?? ''),
                'short_description' => (string) ($sourceCategoryRow['short_description'] ?? ''),
                'parent_id' => $parentId ?: 0,
                'status' => (($sourceCategoryRow['status'] ?? 'hidden') === 'active') ? 'hidden' : (string) ($sourceCategoryRow['status'] ?? 'hidden'),
                'created_at' => '',
                'updated_at' => '',
                'language_code' => $targetLanguageCode,
            ],
        ];
    }

    private function buildCategoryTranslationUi(int $categoryId, string $currentLanguageCode, array $availableLanguageCodes): array {
        $availableLanguageCodes = ee_collect_lang_codes($availableLanguageCodes);
        $state = EntityTranslationService::getTranslationState('category', $categoryId, $availableLanguageCodes);
        if ($state === []) {
            return [];
        }

        $ui = [
            'existing' => [],
            'missing' => [],
            'current_language_code' => strtoupper($currentLanguageCode),
            'group_key' => (string) ($state['group_key'] ?? ''),
            'is_draft' => false,
        ];

        foreach ($availableLanguageCodes as $availableLanguageCode) {
            $translation = $state['translations'][$availableLanguageCode] ?? null;
            if (is_array($translation)) {
                $ui['existing'][] = [
                    'language_code' => $availableLanguageCode,
                    'entity_id' => (int) ($translation['entity_id'] ?? 0),
                    'title' => (string) ($translation['title'] ?? ''),
                    'status' => (string) ($translation['status'] ?? ''),
                    'is_current' => (int) ($translation['entity_id'] ?? 0) === $categoryId,
                    'edit_url' => '/admin/category_edit/id/' . (int) ($translation['entity_id'] ?? 0) . '?language_code=' . rawurlencode($availableLanguageCode),
                ];
                continue;
            }

            $ui['missing'][] = [
                'language_code' => $availableLanguageCode,
                'create_url' => '/admin/category_edit/id?translation_of=' . $categoryId . '&language_code=' . rawurlencode($availableLanguageCode),
            ];
        }

        return $ui;
    }

    private function buildCategoryTranslationDraftUi(int $translationSourceId, string $currentLanguageCode, array $availableLanguageCodes): array {
        $availableLanguageCodes = ee_collect_lang_codes($availableLanguageCodes);
        if ($translationSourceId <= 0) {
            return [];
        }

        return [
            'existing' => [],
            'missing' => [],
            'current_language_code' => strtoupper($currentLanguageCode),
            'group_key' => (string) ((EntityTranslationService::getTranslations('category', $translationSourceId)['group_key'] ?? '')),
            'is_draft' => true,
            'source_entity_id' => $translationSourceId,
            'source_edit_url' => '/admin/category_edit/id/' . $translationSourceId,
            'available_languages' => $availableLanguageCodes,
        ];
    }

    private function renderCategoryTranslationBadges(int $categoryId, array $translationState, array $availableLanguageCodes): string {
        $availableLanguageCodes = ee_collect_lang_codes($availableLanguageCodes);
        $badges = [];
        $translations = (array) ($translationState['translations'] ?? []);

        foreach ($availableLanguageCodes as $availableLanguageCode) {
            if (isset($translations[$availableLanguageCode])) {
                $translation = $translations[$availableLanguageCode];
                $editUrl = '/admin/category_edit/id/' . (int) ($translation['entity_id'] ?? 0) . '?language_code=' . rawurlencode($availableLanguageCode);
                $badges[] = '<a href="' . htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') . '" class="badge text-bg-primary text-decoration-none me-1">' . htmlspecialchars((string) $availableLanguageCode, ENT_QUOTES, 'UTF-8') . '</a>';
                continue;
            }

            $createUrl = '/admin/category_edit/id?translation_of=' . $categoryId . '&language_code=' . rawurlencode($availableLanguageCode);
            $badges[] = '<a href="' . htmlspecialchars($createUrl, ENT_QUOTES, 'UTF-8') . '" class="badge text-bg-light text-decoration-none border me-1">+' . htmlspecialchars((string) $availableLanguageCode, ENT_QUOTES, 'UTF-8') . '</a>';
        }

        return implode('', $badges);
    }

    private function toggleCategorySearchBranchFromList(array $params, bool $enabled): void {
        $this->access = [Constants::ADMIN, Constants::MODERATOR];
        if (!SysClass::getAccessUser($this->logged_in, $this->access)) {
            SysClass::handleRedirect();
            exit();
        }
        if (!$this->requireCsrfRequest([
            'initiator' => __METHOD__,
            'redirect' => ENV_URL_SITE . '/admin/categories',
        ])) {
            return;
        }

        $categoryId = 0;
        if (in_array('id', $params, true)) {
            $keyId = array_search('id', $params, true);
            if ($keyId !== false && isset($params[$keyId + 1])) {
                $categoryId = (int) filter_var($params[$keyId + 1], FILTER_VALIDATE_INT);
            }
        }

        $this->loadModel('m_categories');
        $languageCode = ee_get_default_content_lang_code((string) ($_GET['language_code'] ?? \classes\system\Session::get('admin_categories_lang')));
        \classes\system\Session::set('admin_categories_lang', $languageCode);

        if ($categoryId > 0) {
            $this->notifyOperationResult(
                $this->models['m_categories']->updateCategorySearchBranchState($categoryId, $enabled, $languageCode),
                [
                    'success_message' => $enabled
                        ? ($this->lang['sys.search_branch_enabled'] ?? 'Поиск для ветки категории включён')
                        : ($this->lang['sys.search_branch_disabled'] ?? 'Поиск для ветки категории отключён'),
                    'default_error_message' => $this->lang['sys.error'] ?? 'Ошибка',
                ]
            );
        } else {
            ClassNotifications::addNotificationUser($this->logged_in, [
                'text' => $this->lang['sys.required_id_parameter_missing'] ?? 'Required parameter id is missing.',
                'status' => 'warning',
            ]);
        }

        SysClass::handleRedirect(200, ENV_URL_SITE . '/admin/categories?language_code=' . rawurlencode($languageCode));
    }

    private function renderCategorySearchStateCell(array $item): string {
        $isEnabled = !empty($item['search_enabled']);
        $scopeMask = (int) ($item['search_scope_mask'] ?? Constants::SEARCH_SCOPE_ALL);
        $badges = [];

        $badges[] = $isEnabled
            ? '<span class="badge text-bg-success me-1">' . htmlspecialchars((string) ($this->lang['sys.yes'] ?? 'Да'), ENT_QUOTES, 'UTF-8') . '</span>'
            : '<span class="badge text-bg-secondary me-1">' . htmlspecialchars((string) ($this->lang['sys.no'] ?? 'Нет'), ENT_QUOTES, 'UTF-8') . '</span>';

        if ($isEnabled) {
            foreach ($this->getSearchScopeLabelsForCategories() as $bit => $label) {
                if (($scopeMask & $bit) === $bit) {
                    $badges[] = '<span class="badge text-bg-light border text-dark me-1">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
                }
            }
            if ($scopeMask === 0) {
                $badges[] = '<span class="badge text-bg-warning text-dark me-1">' . htmlspecialchars((string) ($this->lang['sys.not_assigned'] ?? 'Не назначено'), ENT_QUOTES, 'UTF-8') . '</span>';
            }
        }

        return implode('', $badges);
    }

    private function getSearchScopeLabelsForCategories(): array {
        return [
            Constants::SEARCH_SCOPE_PUBLIC => (string) ($this->lang['sys.search_scope_public_label'] ?? 'Публичный сайт'),
            Constants::SEARCH_SCOPE_MANAGER => (string) ($this->lang['sys.search_scope_manager_label'] ?? 'Рабочий интерфейс'),
            Constants::SEARCH_SCOPE_ADMIN => (string) ($this->lang['sys.search_scope_admin_label'] ?? 'Системный интерфейс'),
        ];
    }
}
