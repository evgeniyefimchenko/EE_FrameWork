# API Reference

<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep integration contracts current -->

Этот раздел — справочный снимок developer-facing API EE_FrameWork. Он не заменяет чтение исходников, но помогает быстро вспомнить ключевые сигнатуры.

## Bootstrap

### `ee_bootstrap_prepare_core(): array`

Загружает `inc/configuration.php`, вычисляет runtime-константы, подключает `inc/startup.php` и применяет раннюю инициализацию ядра.

### `ee_bootstrap_runtime(): void`

Поднимает autoload, logger, core hooks и project-level слой `custom/`.

### `ee_bootstrap_preload(): void`

Готовит preload/runtime-контур для OPcache preload.

## ControllerBase

### `getPathController(bool $killApp = false): string`

Возвращает URL-путь к текущему модулю контроллера.

### `showLayout(array $parameters): void`

Отрисовывает layout и финальный HTML.

### `loadModel(string $model, array $arg = [], string $path = '', bool $reload = false): void`

Подключает модель текущего модуля.

### `normalizeOperationResult(mixed $result, array $options = []): OperationResult`

Нормализует legacy- и standard-результаты в единый контракт.

### `notifyOperationResult(mixed $result, array $options = []): OperationResult`

Нормализует результат и показывает admin notification.

### `requireAccess(array $access = [], array $options = []): bool`

Единый guard controller/action-уровня:

- проверяет доступ текущего пользователя;
- умеет корректно отвечать для обычного HTTP и AJAX;
- логирует отказ доступа;
- поддерживает redirect и user-facing message policy через `options`.

## Router

### `setPath(string $path): void`

Задаёт корневую папку контроллеров.

### `delegate(): void`

Разбирает маршрут и вызывает нужный контроллер/action.

### `clearRouteCache(): void`

Очищает route cache.

### `isRouteCacheEnabled(): bool`

Возвращает статус route cache.

### `getRouteCacheBackend(): string`

Возвращает backend `file|redis`.

## View

### `set(string $name, mixed $value, bool $overwrite = false): bool`

Передаёт переменную в шаблон.

### `get(string $name): mixed`

Возвращает значение переменной шаблона.

### `getVars(): array`

Возвращает весь набор variables.

### `remove(string $name): void`

Удаляет переменную.

### `read(string $templateName, bool $cache = true, string $addPath = '', bool $fullPath = false): string`

Рендерит шаблон.

## Hook

### `Hook::add(string $key, $callback, int $priority = 10, ?string $source = null, ?string $extensionId = null): bool`

Регистрирует callback.

### `Hook::run(string $key, ...$args): void`

Запускает все callback-ы события.

### `Hook::filter(string $key, $value, ...$args)`

Пропускает значение через цепочку callback-ов.

### `Hook::until(string $key, $default = null, ...$args)`

Возвращает первый ненулевой результат.

### `Hook::remove(string $key): bool`

Удаляет весь hook key.

### `Hook::removeCallback(string $key, $callback): bool`

Удаляет конкретный callback.

### `Hook::removeBySource(string $source): int`

Удаляет callback-ы по metadata source.

### `Hook::hasCallback(string $key, $callback): bool`

Проверяет наличие callback-а.

### `Hook::getAllHooks(): array`

Возвращает все hooks с metadata.

### Практические core hook key для auth-routing

- `auth.landing_url` меняет адрес для сценариев, которые вызывают метод `ControllerBase::getDefaultAuthorizedLandingUrl()`.
- `auth.route_guard` позволяет проекту перенаправить авторизованного пользователя по контексту запроса. Доступ к действиям проверяют контроллеры. [Аутентификация и права](06_Auth.md)

## Users

### `getUserData($id = 0, $create_table = false)`

Возвращает подготовленные данные пользователя.

### `setUserData(int $userId = 0, array $fields = []): int`

Обновляет данные пользователя.

### `getUsersData($order = 'user_id ASC', $where = null, $start = 0, $limit = 100, bool $deleted = false)`

Список пользователей.

### `getUserOptions($userId)`

Возвращает UI/options пользователя.

### `setUserOptions($userId, $options = '')`

Сохраняет пользовательские options.

## ModelUserEdit

### `getUserRolePropertySetIds(int $roleId): array`

Возвращает ID наборов свойств, назначенных роли пользователя.

### `getUserPropertySetIds(int $userId): array`

Возвращает ID наборов свойств, которые должны быть доступны пользователю через его роль.

### `updateUserRolePropertySets(int $roleId, mixed $setIds): OperationResult`

Перезаписывает привязки роли пользователя к наборам свойств в `ee_user_role_to_property_set`.

### `ensureUserPropertyInfrastructure(): bool`

Проверяет и при необходимости подготавливает инфраструктуру пользовательских свойств:

- `entity_type=user` в таблицах свойств;
- таблицу связи ролей и наборов свойств.

## AuthService

Класс отвечает за единый auth-hub:

- local login;
- logout;
- challenge-based recovery/setup;
- identity linking;
- soft-delete lifecycle.

Практически это основной orchestration-класс auth-системы.

## CacheManager

### `resolveBackend(): string`

Возвращает `file|redis`.

### `isCached(string $param): string|false`

Проверяет наличие HTML cache entry.

### `getCache(string $cacheKey): string`

Читает содержимое кэша.

### `setCache(string $content, string $param): void`

Пишет HTML cache entry.

### `clearCache(string $param): void`

Удаляет одну cache entry.

### `clearAllCache(): void`

Очищает HTML, block и route cache проекта.

## CronAgentService

### `CronAgentService::getSummary(): array`

Возвращает сводку по агентам, лимитам scheduler-а и команде минутного запуска.

### `CronAgentService::getAgents(int $limit = 200): array`

Возвращает список настроенных cron-агентов.

### `CronAgentService::saveAgent(array $agentData): OperationResult`

Создаёт или обновляет cron-агента.

### `CronAgentService::runDueAgents(string $triggerSource = 'scheduler'): OperationResult`

Выполняет один минутный проход scheduler-а.

### `CronAgentService::runAgentNow(int|string $idOrCode, string $triggerSource = 'manual'): OperationResult`

Запускает конкретный агент вручную.

### `CronAgentService::recoverStaleAgents(): OperationResult`

Снимает stale locks и переводит зависшие run-ы в failed.

## CronAgentRegistry

### `CronAgentRegistry::getHandlers(): array`

Возвращает список встроенных handler-ов cron-агентов.

### `CronAgentRegistry::runHandler(string $handler, array $payload = [], array $context = []): array`

Выполняет встроенный handler cron-агента.

## EntityPublicUrlService

### `EntityPublicUrlService::buildEntityUrl(string $entityType, int $entityId, ?string $languageCode = null, bool $absolute = true, ?bool $includeLanguageQuery = null): string`

Собирает public URL сущности по semantic contract.

### `EntityPublicUrlService::resolvePath(string $routePath, ?string $preferredLanguageCode = null): ?array`

Резолвит semantic path в `entity_type/entity_id/language_code`.

### `EntityPublicUrlService::buildHreflangLinks(string $entityType, int $entityId, array $availableLanguageCodes = []): array`

Возвращает canonical alternate links для layout/meta.

## ModelPublicCatalog

### `ModelPublicCatalog::getPagePayload(int $pageId, string $languageCode = ENV_DEF_LANG): ?array`

Собирает публичный payload страницы:

- breadcrumbs
- description
- gallery
- contacts
- details
- map
- domain-specific blocks
- related pages

### `ModelPublicCatalog::getCategoryPayload(int $categoryId, string $languageCode = ENV_DEF_LANG): ?array`

Собирает публичный payload категории:

- overview text
- left/right rich text blocks
- gallery
- map
- child categories
- direct pages

## EntityTranslationService

### `EntityTranslationService::ensureInfrastructure(bool $force = false): void`

Создаёт и обновляет таблицу `ee_entity_translations`.

### `EntityTranslationService::ensureEntity(string $entityType, int $entityId): array`

Гарантирует, что сущность участвует в translation-группе.

### `EntityTranslationService::linkEntityToSource(string $entityType, int $entityId, int $sourceEntityId): array`

Привязывает новую языковую версию к translation-группе исходной сущности.

### `EntityTranslationService::getTranslationState(string $entityType, int $entityId, array $availableLanguageCodes = []): array`

Возвращает текущее состояние переводов сущности, включая существующие и отсутствующие языковые версии.

### `EntityTranslationService::getTranslatedEntityId(string $entityType, int $sourceEntityId, string $targetLanguageCode): ?int`

Возвращает ID перевода в нужной локали, если он уже существует.

### `EntityTranslationService::duplicatePropertyValuesFromSource(string $entityType, int $sourceEntityId, int $targetEntityId, string $sourceLanguageCode, string $targetLanguageCode): int`

Копирует property values из исходной языковой версии в новую сущность-перевод.

### `EntityTranslationService::removeEntityTranslation(string $entityType, int $entityId): void`

Удаляет translation-связь сущности и ребалансирует primary-версию группы.

## Logger

### `Logger::bootstrap(): void`

Инициализирует logger runtime и `request_id`.

### `Logger::debug|info|notice|warning|error|critical|audit(...)`

Основные structured logging методы.

### `Logger::legacy(...)`

Wrapper для старых вызовов `preFile`.

### `Logger::getRequestId(): string`

Возвращает `request_id` текущего запроса.

## OperationResult

### `OperationResult::success(...)`

Успешный результат мутации.

### `OperationResult::failure(...)`

Операционная ошибка.

### `OperationResult::validation(...)`

Ошибка валидации.

### `OperationResult::fromLegacy(...)`

Адаптер старых форматов к единому контракту.

### `isSuccess(): bool`

Проверка успешности.

### `isFailure(): bool`

Проверка ошибки.

### `getId(?array $keys = null): int`

Извлекает идентификатор сущности из результата.

## SysClass: часто используемые методы

### `SysClass::getModelObject(...)`

Быстрый доступ к модели вне контроллера.

### `SysClass::getAccessUser(...)`

Проверка ролей и доступа.

### `SysClass::handleRedirect($code = 404, $url = ENV_URL_SITE): void`

Redirect и штатный error flow.

### `SysClass::ee_cleanArray(...)`, `ee_cleanString(...)`

Базовая очистка входных данных.

### `SysClass::createDirectoriesForFile(...)`

Создание нужных директорий перед записью файла.

### `SysClass::installAiProfilesSchema(): void`

Создаёт или обновляет таблицу `ee_ai_profiles` для ИИ-профилей.

## LegalConsentService

### `LegalConsentService::ensureInfrastructure(...)`

Добивает колонками `ee_users` под обязательные согласия для существующих проектов.

### `LegalConsentService::getSubmittedFlags(array $input): array`

Нормализует два обязательных чекбокса:

- `privacy_policy_accepted`
- `personal_data_consent_accepted`

### `LegalConsentService::hasRequiredConsents(array $userData): bool`

Проверяет, что пользователь принял оба обязательных документа.

### `LegalConsentService::updateUserConsents(int $userId, array $input, string $source = 'web'): bool`

Обновляет согласия пользователя и сохраняет metadata принятия.

## ApiKeyService

### `ApiKeyService::ensureInfrastructure(bool $force = false): void`

Создаёт таблицу API-ключей пользователей.

### `ApiKeyService::generateForUser(int $userId, string $label = 'Default API key', string $scope = ApiKeyService::CONTENT_WRITE): array`

Выдаёт активному администратору отдельный ключ с одной областью из `ApiKeyService::SCOPES`. Возвращает полный ключ в `api_key` только при выдаче. В БД сохраняет SHA-256, префикс, область и метаданные. В PHP область по умолчанию равна `content:write`, поэтому при выдаче ключа для чтения передайте `ApiKeyService::CONTENT_READ` явно. В админке администратор выпускает ключ для своего профиля с выбранной областью.

### `ApiKeyService::getActiveKeysForUser(int $userId): array`

Возвращает активные ключи владельца по убыванию `api_key_id`. В списке доступны `key_prefix`, `label`, `access_scope` и метаданные использования.

### `ApiKeyService::revokeForUser(int $userId, int $apiKeyId): bool`

Отзывает активный ключ по ID и владельцу. Возвращает `true`, если запись изменилась.

### `ApiKeyService::resolveActiveKey(string $rawKey): ?array`

Проверяет raw-ключ и возвращает metadata ключа вместе с пользователем.

### `ApiKeyService::touchKeyUsage(int $apiKeyId, ?string $ip = null): void`

Обновляет `last_used_at` и `last_used_ip`.

### `ApiKeyService::extractRequestApiKey(): string`

Читает ключ из `Authorization: Bearer ...`, `Authorization: ApiKey ...` или `X-API-Key`.

## ModelAiSettings

### `ensureInfrastructure(): void`

Гарантирует наличие таблицы `ee_ai_profiles`.

### `getProviderOptions(): array`

Возвращает список поддерживаемых провайдеров для select box.

### `getProfiles(): array`

Возвращает компактный список профилей для `/admin/ai_profiles`.

### `getProfileById(int $profileId): ?array`

Возвращает профиль для карточки редактирования без раскрытия полного API-ключа.

### `getDefaultProfile(): array`

Возвращает структуру нового профиля по умолчанию.

### `getProviderSettingsContext(string $provider, array $profile = []): array`

Готовит provider-specific данные для AJAX-панели настроек.

### `saveProfile(array $input, int $profileId = 0): int`

Создаёт или обновляет профиль, валидирует `profile_code`, `api_base_url`, `provider_settings` и шифрует новый API-ключ.

### `searchProviderModels(string $provider, int $profileId = 0, string $query = '', int $limit = 50): array`

Возвращает нормализованный список моделей для поля поиска. Использует каталог провайдера, кеш `cache/ai/` и fallback-списки.

### `testConnection(int $profileId): array`

Проверяет сохранённый профиль через models endpoint провайдера и сохраняет `last_test_*` поля.

### `getProfileStats(): array`

Возвращает базовую статистику для `/admin/ai_statistics`: всего профилей, включённые, выключенные и с сохранённым ключом.

## ContentApiService

`classes\system\ContentApiService` работает внутри загруженного фреймворка. Контроллер `/api/v1` проверяет ключ активного администратора. При прямом вызове PHP проверку доступа выполняет вызывающий код.

| Область ключа | Доступ по HTTP |
|---|---|
| `schema:read` | Чтение схемы |
| `content:read` | Чтение схемы, отдельной сущности, списка и поиск |
| `content:write` | Все операции чтения, создание через `POST`, изменение через `PUT` или `PATCH` |

### `$service->getEntity(string $entityType, int $entityId, string $languageCode = ''): OperationResult`

Читает категорию или страницу вместе с `properties`.

### `$service->listEntities(string $entityType, array $query): OperationResult`

Для `page` передайте `category_id`, для `category` передайте `type_id`. В обоих случаях обязателен `language_code`. Для точного поиска по скалярному полю добавьте `set_key`, `property_key`, `field_uid` и строку `value`. Артикулы `00123` и `123` различаются.

При успехе `getData()['items']` содержит краткие записи в порядке возрастания ID. `limit` принимает от 1 до 100, по умолчанию 25. Передавайте `next_after_id` в `after_id` с прежним фильтром до получения `null`. При точном поиске даже пустая страница может содержать курсор продолжения.

### `$service->createEntity(string $entityType, array $payload): OperationResult`

Создаёт категорию или страницу и сохраняет переданные `properties` в одной транзакции.

### `$service->updateEntity(string $entityType, int $entityId, array $payload, ?string $ifMatch = null): OperationResult`

Обновляет переданные поля сущности и значения свойств. Для изменения одного поля свойства передай его UID и новое значение. Остальные UID сохранят свои значения.

Параметр `ifMatch` принимает `ETag` карточки. Проверка и запись проходят в одной транзакции. При несовпадении результат содержит `precondition_failed`, HTTP API отвечает 412.

### `$service->getEntitySchema(string $entityType, int $contextId, string $languageCode = ''): OperationResult`

Передай положительный целочисленный `$contextId` из целевой установки. Для `page` это ID категории (`category_id`), для `category` это ID типа категории (`type_id`). Контекст должен существовать для выбранного языка. Результат содержит `entity_fields`, `entity_defaults` и назначенные `properties`.

Для записи через `createEntity()` и `updateEntity()` передавай `set_key`, `property_key` и `fields[].uid` из одной записи схемы. Допустима также пара локальных `set_id` и `property_id`. При одновременной передаче ключей и ID все идентификаторы должны указывать на одно назначение. При несовпадении сервис возвращает `validation_error` до записи.

Пример чтения схемы страницы для известного `$categoryId` после проверки доступа.

```php
$service = new \classes\system\ContentApiService();
$result = $service->getEntitySchema('page', $categoryId, 'RU');
if ($result->isSuccess()) {
    $properties = $result->getData()['properties'];
}
```

Схема поля свойства содержит `uid`, `type`, значения `default` и `value`, а также параметры ввода. Пример значения `date-range`.

```json
{
  "from": "01.06",
  "to": "15.06"
}
```

В повторяемом свойстве поле `date-range` содержит массив таких объектов. Диапазон дат участвует в поисковом индексе. Фильтрацию по пересечению диапазонов реализует прикладной код.

У поля `repeatable-group` схема дочерних полей находится в `fields`, строки группы хранятся в `value`. Фрагмент значения поля приведён ниже.

```json
{
  "uid": "prices",
  "type": "repeatable-group",
  "value": [
    {
      "values": {
        "period": { "from": "01.06", "to": "15.06" },
        "price": "2500"
      }
    }
  ]
}
```

В повторяемом родительском свойстве `value` поля `repeatable-group` содержит двумерный массив. Внешний индекс выбирает элемент родителя, внутренний индекс выбирает строку группы. Значения участвуют в поиске. Для фильтрации по вложенным датам или ценам нужна прикладная логика.

Контроллер `/api/v1` ограничивает частоту запросов и пишет в журнал аудита успешное чтение схем, сущностей и коллекций, создание и обновление. Ошибки возвращаются в формате JSON. [Контракт HTTP API](13_CatalogApi.md)

## Константы, которые нужно помнить

- `ENV_SITE_PATH`
- `ENV_APP_DIRECTORY`
- `ENV_CONTROLLER_PATH`
- `ENV_CONTROLLER_NAME`
- `ENV_CONTROLLER_ACTION`
- `ENV_CONTROLLER_ARGS`
- `ENV_CONTROLLER_FOLDER`
- `ENV_CACHE`
- `ENV_CACHE_PATH`
- `ENV_CACHE_BACKEND`
- `ENV_ROUTING_CACHE_ENABLED`
- `ENV_ROUTING_CACHE_BACKEND`
- `ENV_AUTH_TRANSPORT`
- `ENV_AUTH_MAX_ACTIVE_SESSIONS_PER_USER`
- `ENV_CUSTOM_PATH`
- `ENV_DEF_LANG`
- `ENV_LEGAL_OPERATOR_STATUS`
- `ENV_LEGAL_OPERATOR_NAME`
- `ENV_LEGAL_OPERATOR_ADDRESS`
- `ENV_LEGAL_OPERATOR_INN`
- `ENV_LEGAL_OPERATOR_OGRN`
- `ENV_LEGAL_PRIVACY_POLICY_VERSION`
- `ENV_LEGAL_PERSONAL_DATA_CONSENT_VERSION`
- `ENV_LEGAL_PERSONAL_DATA_DISTRIBUTION_CONSENT_VERSION`
- `ENV_SECRET_KEY`

`ENV_ROUTING_CACHE` считается legacy-алиасом. Для новых проектов используйте только `ENV_ROUTING_CACHE_ENABLED`.

## CLI команды, которые важно помнить

- `php app/cron/run.php`
- `php inc/cli.php cron:run-agents`
- `php inc/cli.php cron:run-agent <id|code>`
- `php inc/cli.php cron:import <job_id>`
- `php inc/cli.php ops:health-check`

## Что читать после API Reference

Если вы ищете не сигнатуру, а способ применения, возвращайтесь в тематические разделы:

- [Models](03_Models.md)
- [Views](04_Views.md)
- [Hooks](05_Hooks.md)
- [Auth](06_Auth.md)
- [Cache](07_Cache.md)
- [Debug](08_Debug.md)
## Локализация

| Метод | Результат |
|---|---|
| `Lang::get($key, $default)` | Значение текущего языка, резервного языка или переданный запасной вариант |
| `Lang::load($namespace)` | Словарь пространства текущего языка |
| `Lang::getByPrefix($prefix)` | Строки текущего языка с указанным префиксом |
| `Lang::init($code)`, `Lang::getAll()` | Плоский массив для существующих PHP-вызовов |
| `ControllerBase::renderClientTranslations($language, $packages)` | HTML для подключения разрешённых пакетов в макете |

[Полный контракт](19_Localization.md).
