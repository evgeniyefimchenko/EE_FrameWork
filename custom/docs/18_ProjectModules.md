# Проектные модули

<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 -->

Добавьте описание в `custom/modules/<id>/module.json`, а PHP-класс обработчика в `custom/src/`. Пакет свойств в том же каталоге указывается полем `model`.

```json
{
  "format": 1,
  "id": "shop.lookup",
  "core": {"min": "6.0.0", "before": "7.0.0"},
  "model": "catalog.ru.json",
  "permissions": {"shop.lookup.read": ["manager"]},
  "routes": [
    {
      "name": "order-status",
      "method": "GET",
      "permission": "shop.lookup.read",
      "handler": "custom\\OrderStatus::read"
    }
  ]
}
```

1. Выполните `php inc/cli.php module:check`. Команда проверяет версии, зарезервированный префикс прав модуля, конфликты маршрутов и формат указанного пакета. В JSON также выдаются штатные права ядра.
2. Если в модуле есть пакет свойств, вызовите `content:model-plan` и `content:model-apply` с путём к нему.
3. Добавьте ID в JSON-массив `custom/modules/enabled.json`. Для этого примера массив выглядит как `["shop.lookup"]`. Маршрут модуля доступен как `GET /modules/run/order-status`. Обработчик - публичный статический метод, получает ID текущего пользователя и возвращает массив.

Роль проверяет ядро. При использовании POST, PUT, PATCH или DELETE передайте токен штатного `CsrfService::tokenForUrl()` для пути маршрута через заголовок `X-CSRF-Token`. Разрешения модели и доступ к конкретному объекту проверяет обработчик. Прикладные данные описываются штатными свойствами и наборами. Для наблюдения за событиями проекта подключайте хуки в `custom/hooks.php`.
## Перевод модуля

Зарегистрируйте пространство имён модуля в `custom/localization.php` и разместите словари в `custom/modules/<module>/langs/<code>.php`. Зарегистрируйте клиентский пакет, если строки нужны в JS. [Словари, права и пересборка](19_Localization.md).
