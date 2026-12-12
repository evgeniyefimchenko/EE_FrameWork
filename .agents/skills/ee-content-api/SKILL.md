---
name: ee-content-api
description: Чтение схемы и работа со значениями страниц и категорий через HTTP Content API v1 в EE_FrameWork. Используй для интеграции, частичного PATCH карточки и разбора ошибок 403 или 422 при работе со свойствами.
---

# Запись отдельного поля через Content API

<!-- @ee-align 257 | @ee-flow 11>3>8 -->

Для изучения схемы достаточно ключа `schema:read`. Для чтения карточки, списка или поиска используй `content:read` активного администратора. Изменение требует `content:write`. Передавай ключ серверным запросом в `Authorization: Bearer`.

| Что запросили | Откуда брать поля |
|---|---|
| Схема страницы товара по ID его категории | `GET /api/v1/pages/schema?category_id={category_id}&language_code=RU` |
| Схема категории по ID её типа | `GET /api/v1/categories/schema?type_id={type_id}&language_code=RU` |
| Текущие значения карточки по ID страницы | `GET /api/v1/pages/id/{page_id}?language_code=RU` |
| Карточка по SKU | `GET /api/v1/pages?category_id={id}&language_code=RU&set_key={key}&property_key={key}&field_uid=sku&value=00123` |
| Один локализованный реквизит на карточку в коллекции | `GET /api/v1/pages?category_id={id}&language_code=RU&set_key={key}&property_key={key}&field_uid=sku` возвращает `items[].field_value` |

Для переносимого кода возьми `set_key`, `property_key` и `fields[].uid` из одной записи схемы. Поиск сохраняет ведущие нули. Передавай `next_after_id` в `after_id` до получения `null`, в том числе после пустой страницы. Перед изменением по SKU убедись, что совпадение единственное.

Сохрани `ETag` из GET карточки и передай его как `If-Match` при записи, сохранив кавычки. При HTTP 412 перечитай карточку, проверь изменения и пересобери PATCH.

Для записи одного поля отправь только изменяемое значение. Пример тела `PATCH /api/v1/pages/id/{page_id}?language_code=RU` с `Content-Type: application/json` для схемы, вернувшей ключи `product.details`, `product.pricing` и UID `price`.

```json
{"properties":[{"set_key":"product.details","property_key":"product.pricing","fields":[{"uid":"price","value":2500}]}]}
```

Отсутствующее в PATCH поле сохраняет прежнее значение. Число `0` допустимо для обязательного числового поля. Если передан UID списка или `repeatable-group`, заменяется всё значение этого UID. Чтобы изменить один вложенный элемент, сначала прочитай список и сохрани остальные элементы в отправляемом значении.

Допустимы локальные `set_id` и `property_id` из одной записи схемы. При `422` прочитай `code` и `context`. Проверь язык, ключи или ID и UID по актуальной схеме. Неизвестный или повторный UID отменяет запрос целиком. При `403/api_scope_forbidden` сверь операцию с правами ключа. Для проверки успешного PATCH сравни в повторном GET целевое поле и соседнее значение, например цену и SKU.

[Контракт API и форматы полей](../../../custom/docs/13_CatalogApi.md) · [Проверка по HTTP и БД](../../../tests/api-keys.php)
