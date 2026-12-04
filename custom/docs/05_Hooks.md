# Hooks и расширяемость

EE_FrameWork поддерживает расширение через hooks. Это основной способ добавить проектное поведение без правок ядра.

## Где регистрировать свои hooks

Правильное место:

```text
/custom/hooks.php
```

Неправильные места:

- `inc/hooks.php` — это core-only слой;
- `inc/startup.php` — это core autoload, а не проектная точка расширения.

## Быстрый пример

```php
<?php

ee_add_custom_hook('afterUpdatePageData', [\custom\MyHooks::class, 'afterUpdatePageData'], 20);
```

## Базовый API Hook

- `Hook::add($key, $callback, $priority = 10, $source = null, $extensionId = null)`
- `Hook::run($key, ...$args)`
- `Hook::filter($key, $value, ...$args)`
- `Hook::until($key, $default = null, ...$args)`
- `Hook::remove($key)`
- `Hook::removeCallback($key, $callback)`
- `Hook::removeBySource($source)`
- `Hook::hasCallback($key, $callback)`
- `Hook::getAllHooks()`

## Какой метод когда использовать

### Hook::run()

Используйте, когда просто нужно уведомить подписчиков о событии.

Пример:

- после сохранения страницы;
- после обновления индекса поиска;
- после rebuild lifecycle.

### Hook::filter()

Используйте, когда нужно пропустить значение через цепочку обработчиков.

Пример:

- изменить catalog документации;
- модифицировать payload до сохранения;
- адаптировать результат без переписывания ядра.

### Hook::until()

Используйте, когда один из обработчиков может принять решение и остановить цепочку.

Пример:

- разрешить/запретить действие;
- вернуть кастомный путь обработки;
- short-circuit интеграцию.

## Приоритеты

Приоритет меньше — выполняется раньше.

Практический стиль:

- `10` — обычный обработчик;
- `5` — обработчик, который должен вмешаться раньше;
- `50+` — пост-обработка или логирование.

## Metadata hooks

У hooks есть metadata:

- `source`
- `extension_id`
- `priority`

Это важно для:

- точечного снятия callbacks;
- диагностики, кто именно подписался на событие;
- безопасного отключения проектного слоя.

## Custom-слой и автозагрузка

Собственный код не нужно регистрировать в `startup.php`.

Достаточно:

- положить класс в `custom/src/...`;
- использовать namespace `custom\...`;
- зарегистрировать hook в `custom/hooks.php`.

Bootstrap сам поднимет namespace `custom\`.

## Что должно жить в custom

`custom/` содержит хуки, сервисы и интеграции конкретного проекта. Для подключения проектного HTTP-маршрута положите манифест модуля в `custom/modules/<id>/module.json`, а класс обработчика в `custom/src/`.

```text
custom/
├─ hooks.php
├─ bootstrap.php
├─ modules/
│  ├─ enabled.json
│  └─ <id>/module.json
└─ src/
   └─ ...
```

Контроллеры, модели и представления приложения размещаются в `app/`. Для включённого модуля запрос `/modules/run/{name}` принимает штатный контроллер `app/modules/index.php`. Метод HTTP, право и обработчик задаёт манифест. [Контракт проектного модуля](/docs/project-modules)

## Практические сценарии

### Логирование события

```php
ee_add_custom_hook('afterUpdatePageData', static function ($pageId, $payload) {
    \classes\system\Logger::audit('pages', 'Page updated from custom hook', [
        'page_id' => $pageId,
        'payload' => $payload,
    ]);
}, 30);
```

### Модификация данных каталога документов

```php
ee_add_custom_hook('C_docsCatalog', [\custom\docs\ProjectDocsPlugin::class, 'filterCatalog'], 10);
```

Практический смысл этого примера такой:

- `app/docs/...` отвечает только за публичный docs-модуль;
- `custom/src/docs/ProjectDocsPlugin.php` поставляет каталог и HTML документа;
- источник контента лежит в `custom/docs/manifest.json` и `custom/docs/*.md`.

### Пост-обработка после сохранения

```php
ee_add_custom_hook('afterUpdatePropertySetComposition', [\custom\PropertyHooks::class, 'afterSetComposition'], 20);
```

### Auth-роутинг и разделение контуров

`ControllerBase` вызывает два хука. Фильтр `auth.landing_url` получает внутренний адрес перехода, числовую роль и строку `core`. Обработчик `auth.route_guard` получает контекст запроса авторизованного пользователя и может вернуть адрес перенаправления.

```php
<?php

ee_add_custom_hook('auth.landing_url', [\custom\ProjectAuthPolicy::class, 'filterLandingUrl'], 10);
ee_add_custom_hook('auth.route_guard', [\custom\ProjectAuthPolicy::class, 'guardRoute'], 10);
```

Права проверяет контроллер при каждом обращении к действию. Менеджер уже направляется в `/manager` штатным контроллером админки. Проектный хук нужен, если требуется дополнительное правило перенаправления. [Роли и права доступа](/docs/auth)

## Правила хорошего hook-кода

- hook должен быть коротким и понятным;
- тяжёлую логику выносите в сервисный класс;
- не используйте hooks как замену нормального контроллера или модели;
- если hook может упасть, логируйте это явно;
- не меняйте структуру аргументов хаотично от обработчика к обработчику.
