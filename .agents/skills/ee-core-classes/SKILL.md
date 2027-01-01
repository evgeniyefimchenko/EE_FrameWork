---
name: ee-core-classes
description: Выбор и вызов штатных PHP-классов EE_FrameWork при разработке контроллера, модели, хука или сервиса. Используй для доступа к моделям, свойствам, представлению, кешу, файлам, журналу и защите форм и подключению добровольной аналитики внутри приложения.
---

# Выбор классов EE_FrameWork

<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-intent map registration and analytics to their supported service contracts -->

Выбери строку по задаче, открой исходник и найди вызов этого метода в `app/` или `classes/`. Для PHP-классов ниже используется пространство имён `classes\system`.

| Задача | Как вызвать штатный механизм |
|---|---|
| Зарегистрировать пользователя | Для формы выпусти ключ через `$auth->issueRegistrationOperation($channel, $context)` у экземпляра `AuthService`. Вызови `$auth->registerLocalUser($email, $password, $flags, $key, $channel, $context)` вне чужой транзакции. Проверь `account`, `session` и `replayed` до дальнейших действий. Для повторной отправки используй `$auth->requestActivationResend($email)` с нейтральным публичным ответом. [Контракт 0.2](../../../custom/docs/06_Auth.md), [проверка](../../../tests/registration.php) |
| Получить модель | В контроллере после проверки доступа вызови `$this->loadModel('m_pages')`, затем обратись к `$this->models['m_pages']`. В сервисе вызови `SysClass::getModelObject('admin', 'm_pages')` и проверь результат на `=== false` перед использованием. [ControllerBase](../../../classes/system/ControllerBase.php), [SysClass](../../../classes/system/sysclass.php) |
| Сохранить форму авторизованного пользователя | Проверь доступ через `$this->requireAccess($roles)`. В шаблоне POST-формы передай `CsrfService::tokenForUrl($actionUrl)` скрытым полем `csrf` для точного URL отправки. В обработчике записи проверь метод POST, затем `$this->requireCsrfRequest()`. При отказе заверши обработчик до изменения данных. [ControllerBase](../../../classes/system/ControllerBase.php), [пример скрытого поля](../../../app/admin/views/v_edit_category.php) |
| Получить схему или значения свойств | Для схемы создай экземпляр `ContentApiService`. Метод `getEntitySchema('page', $categoryId, 'RU')` принимает ID категории страницы. Для `'category'` передай ID типа категории. Для чтения значения по проектному ключу используй `ContentBindingService::read($key, $languageCode)`. [Сервис схемы](../../../classes/system/ContentApiService.php), [сервис привязок](../../../classes/system/ContentBindingService.php) |
| Обработать результат операции | Для методов, возвращающих `OperationResult`, проверь `$result->isSuccess()` перед чтением `$result->getData()`. В контроллере для штатного уведомления есть `$this->notifyOperationResult($result)`. [OperationResult](../../../classes/system/OperationResult.php), [пример в админке](../../../app/admin/ImportTrait.php) |
| Передать данные шаблону | В контроллере передай значение через `$this->view->set($name, $value)`, получи HTML через `$this->view->read($templateName)`. [View](../../../classes/system/view.php) |
| Подключить Метрику по отдельному выбору | В `C_afterGetStandardViews` передай в текущие настройки результат `AnalyticsChoice::render($view, $config, true)`. Если на сайте уже есть выбор, подключи `AnalyticsChoice::script()` и адаптер хранилища. При серверной проверке используй только `script()` и `configure(config, adapter)` с `frame.version=1`. После записи перечитай подтверждённое решение и исходный срок. Свяжи старый сигнал отзыва с `veto()`, обновление состояния с `revalidate()`. Проверь две вкладки, старый канал и отсутствие запроса до выбора. Не связывай с обязательными документами. [Класс](../../../classes/system/AnalyticsChoice.php), [примеры и проверка](../../../custom/docs/20_AnalyticsChoice.md) |
| Получить перевод интерфейса и подключить строки для JS | Используй `Lang::get($key, $default)`. Для JS зарегистрируй пакет по инструкции [ee-localization](../ee-localization/SKILL.md). [Lang](../../../classes/system/Lang.php) |
| Расширить поведение | Для события вызови `Hook::run($key, ...$args)`. Для изменения данных используй результат `$value = Hook::filter($key, $value, ...$args)`. [Hook](../../../classes/system/Hook.php), [пример фильтра](../../../app/docs/index.php) |
| Прочитать кеш | У экземпляра `CacheManager` вызови `$hit = $cache->isCached($param)`. При `$hit !== false` прочитай содержимое через `$cache->getCache($hit)`. При промахе сохрани результат через `$cache->setCache($content, $param)`. [CacheManager](../../../classes/system/CacheManager.php) |
| Найти файл по ID | `FileSystem::getFileData($fileId)` возвращает массив метаданных или `null`. [FileSystem](../../../classes/system/FileSystem.php) |
| Записать событие аудита | Используй `Logger::audit($channel, $message, $context)`. [Logger](../../../classes/system/Logger.php) |

Пример разделения ответственности есть в [HTTP-обработчике](../../../app/api/v1.php). Он проверяет ключ и права, затем вызывает сервис схемы. При прямом вызове PHP-сервиса проверка доступа остаётся у вызывающего кода. Для интеграции по HTTP открой [ee-content-api](../ee-content-api/SKILL.md), для выбора владельца свойства и набора открой [ee-properties](../ee-properties/SKILL.md).
