# Content API v1

<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-intent make property discovery and writes predictable -->

Этот раздел описывает generic admin API для чтения, создания и обновления контентных сущностей EE_FrameWork: `categories` и `pages`.

API не привязан к предметной области проекта. Конкретные свойства, наборы и схемы определяются текущей БД и импортированной property model.

## Назначение

`app/api/v1.php` нужен для доверенных административных интеграций:

- получить сущность вместе со значениями свойств;
- получить schema/template для будущего `POST`;
- создать категорию или страницу;
- обновить core-поля и свойства существующей сущности.

Это не публичный пользовательский API. Для frontend, мобильного клиента или сторонних пользователей нужен отдельный контракт доступа.

## Security model

Каждый запрос к `pages` и `categories` проходит через admin API key.

Агенту для получения схемы достаточно ключа с областью `schema:read`. [Права и отзыв API-ключей](14_Security.md#права-и-отзыв-api-ключей)

Ключ можно передать так:

```text
Authorization: Bearer {api_key}
X-API-Key: {api_key}
```

Обязательные правила:

- API key хранится в БД как hash;
- raw-ключ показывается только в момент выдачи;
- пользователь ключа должен быть активен;
- роль пользователя должна быть admin;
- read/write запросы проходят общий throttling;
- операции чтения, создания и обновления должны писать structured audit log;
- расширения API не должны обходить `requireApiAdmin()`.

## Endpoints

```text
GET    /api/v1/pages/id/{id}
GET    /api/v1/pages?category_id={category_id}&language_code={language}
GET    /api/v1/pages/schema?category_id={category_id}
POST   /api/v1/pages
PUT    /api/v1/pages/id/{id}
PATCH  /api/v1/pages/id/{id}

GET    /api/v1/categories/id/{id}
GET    /api/v1/categories?type_id={type_id}&language_code={language}
GET    /api/v1/categories/schema?type_id={type_id}
POST   /api/v1/categories
PUT    /api/v1/categories/id/{id}
PATCH  /api/v1/categories/id/{id}
```

Для коллекций `language_code` обязателен в query. При обращении к схеме или отдельной карточке без явного языка используется основной язык контента. Для записи язык можно передать в query или payload. Явный неизвестный код языка возвращает HTTP 422.

## Поиск и постраничное чтение карточек

Ключ `content:read` разрешает чтение схемы, карточек и коллекций активному администратору. Выдача включает служебные и скрытые записи выбранного контекста. Храните ключ на сервере интеграции.

- `GET /api/v1/pages?category_id=17&language_code=RU` возвращает страницы указанной категории.
- `GET /api/v1/categories?type_id=4&language_code=RU` возвращает категории указанного типа.
- Для точного поиска добавьте `set_key`, `property_key`, `field_uid` и `value`. Например, `&set_key=product.details&property_key=product.identifiers&field_uid=sku&value=00123`. Подставьте ключи из схемы. Допустима также пара `set_id` и `property_id`.
- Для пакетного чтения одного скалярного поля задайте адрес и `field_uid` без параметра `value`. Каждый элемент ответа получит `field_value` из выбранного `language_code`. Значение совпадает со скалярным чтением в полной карточке, включая ноль и значение по умолчанию. Состав ответа точного поиска сохраняется.
- Поиск сравнивает скалярное значение поля, видимое при GET карточки, включая его значение по умолчанию. Сравнение посимвольное и чувствительно к регистру. Значения `00123` и `123` различаются. Поддерживаются одиночные поля `text`, `textarea`, `number`, `date`, `time`, `datetime-local`, `hidden`, `email` и `phone`.
- `data.items` содержит ID, заголовок, статус, язык и ID контекста. Записи отсортированы по возрастанию ID. Укажите `limit` от 1 до 100, по умолчанию 25. Передавайте `data.next_after_id` в параметр `after_id` со всеми прежними условиями, пока курсор не станет `null`. При фильтрации за запрос проверяется до 256 кандидатов, поэтому даже пустая страница может иметь продолжение.

## Schema endpoint

Перед созданием сущности безопаснее запросить schema.

Для страницы:

```text
GET /api/v1/pages/schema?category_id=1
```

Для категории:

```text
GET /api/v1/categories/schema?type_id=1
```

Ответ содержит:

- `entity_type`
- `language_code`
- `context`
- `entity_fields` со списками `required` и `optional`
- `entity_defaults`
- `properties`

Почему schema важна:

- в ней уже есть переносимые `property_key`, `set_key`, локальные `property_id`, `set_id` и UID полей;
- choice-поля возвращают допустимые варианты;
- repeatable и composite fields не нужно собирать наугад;
- integration client не зависит от имён свойств там, где лучше использовать ID.

## Core-поля

Для `page` обязательны:

- `category_id`
- `title`

Частые optional-поля:

- `parent_page_id`
- `status`
- `slug`
- `route_path`
- `short_description`
- `description`

Для `category` обязательны:

- `type_id`
- `title`

Частые optional-поля:

- `parent_id`
- `status`
- `slug`
- `route_path`
- `short_description`
- `description`

## Сохранение после чтения

При чтении карточки по ID сервер возвращает заголовок `ETag`. Сохрани значение вместе с кавычками и передай в `If-Match` при PATCH или PUT. Это позволяет сохранить изменения только для прочитанной версии карточки, включая её свойства.

Если после чтения карточку изменил редактор или другая интеграция, сервер вернёт HTTP 412 с `code: precondition_failed`. Прочитай свежие данные и повтори сохранение нужного поля с новым `ETag`. Успешный PATCH возвращает новый `ETag`. После PUT получи его повторным GET. Действующие клиенты могут отправлять записи без `If-Match`.

## Payload

Core-поля можно передавать на верхнем уровне или внутри `page`/`category`.

Свойства передаются в массиве `properties`.

Для `POST`, `PATCH` и `PUT` возьмите пару `set_key` и `property_key` из одной записи `data.properties[]`. Поле задается через `fields[].uid`. Для обращения по локальным ID передавайте `set_id` и `property_id`. При одновременной передаче ключей и ID все ссылки должны указывать на одно назначение в текущей схеме. Ссылку по одному свойству API принимает при единственном совпадении в доступных наборах. При нескольких совпадениях ответ содержит HTTP 422 и `code: ambiguous_property`. При неизвестном свойстве или несовместимых ссылках API возвращает HTTP 422 и `code: validation_error`. Ядро проверяет все ссылки до сохранения. Запись объекта и значений свойств выполняется в одной транзакции.

Минимальный пример `POST /api/v1/pages`:

```json
{
  "page": {
    "category_id": 1,
    "title": "Example page",
    "status": "active",
    "short_description": "Short public summary",
    "description": "<p>Public description.</p>"
  },
  "properties": [
    {
      "property_id": 10,
      "set_id": 3,
      "fields": [
        {
          "uid": "default_0",
          "type": "text",
          "value": "Example value"
        },
        {
          "uid": "default_1",
          "type": "date-range",
          "value": {
            "from": "01.06",
            "to": "15.06"
          }
        }
      ]
    }
  ]
}
```

Пример `POST /api/v1/categories`:

```json
{
  "category": {
    "type_id": 1,
    "title": "Example category",
    "status": "active"
  },
  "properties": []
}
```

## Repeatable и composite fields

`PATCH` и `PUT` меняют только переданные поля свойства. Например, чтобы изменить цену и сохранить артикул той же карточки, отправьте один UID из схемы:

```json
{"properties":[{"property_id":10,"set_id":3,"fields":[{"uid":"price","value":2500}]}]}
```

Для нового объекта пропущенное поле получает значение по умолчанию. При пустом обязательном поле без значения по умолчанию `POST` возвращает HTTP 422. При обновлении проверяются переданные поля. Число 0 допустимо в обязательном числовом поле.

Каждое поле требует явных `uid` и `value`. Неизвестный или повторный UID, повторная запись свойства в одном наборе, несовместимый `type`, неверная структура значения и очистка обязательного поля приводят к HTTP 422 с `code: validation_error`. Весь запрос откатывается. Поле выбора принимает ключи из `options`. Список и группа заменяются целиком при отправке их UID. Чтобы очистить необязательный список, передайте пустой массив.

Для повторяемых свойств берите schema и меняйте только `value` у нужных `uid`.

Если поле хранит несколько значений, порядок элементов массива должен быть согласован между всеми fields одного composite-свойства. Один индекс массива соответствует одному повторяемому элементу.

Для `date-range` значение одного поля передаётся как объект `{ "from": "...", "to": "..." }`. В repeatable-свойстве это массив таких объектов:

```json
{
  "uid": "period",
  "type": "date-range",
  "value": [
    { "from": "01.06", "to": "15.06" },
    { "from": "16.06", "to": "30.06" }
  ]
}
```

`date-range` индексируется поиском как структурное значение `from/to`. Generic API не превращает его в публичный фильтр по датам: если интеграции нужен поиск по пересечению интервалов, это отдельный прикладной контракт поверх property layer.

Для `repeatable-group` значение передаётся массивом строк. Каждая строка содержит объект `values`, где ключи совпадают с `uid` дочерних fields из schema:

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
    },
    {
      "values": {
        "period": { "from": "16.06", "to": "30.06" },
        "price": "3000"
      }
    }
  ]
}
```

Если группа находится внутри repeatable/composite-свойства, внешний массив соответствует индексу основного элемента, а внутренний массив — строкам группы:

```json
{
  "uid": "prices",
  "type": "repeatable-group",
  "value": [
    [
      {
        "values": {
          "period": { "from": "01.06", "to": "15.06" },
          "price": "2500"
        }
      }
    ]
  ]
}
```

API-клиент не должен пытаться превратить `repeatable-group` в generic materialized filter. Для вложенных дат и цен нужен отдельный domain/nested-filter endpoint или прикладной контракт поверх Content API.

## Что не делать

- не придумывать свои `uid`;
- не отправлять label вместо option value;
- не собирать choice-списки вручную, если schema уже доступна;
- не полагаться на set name для сохранения;
- не использовать admin API key как публичную авторизацию;
- не выводить HTML, полученный через API, без public rich text sanitizer.

## Audit и troubleshooting

Для production-интеграций полезно логировать на стороне клиента:

- endpoint;
- HTTP method;
- request id из ответа или логов;
- entity type;
- entity id;
- user/integration label API key.

На стороне EE_FrameWork операции API должны оставлять structured audit log. Ошибки API возвращаются JSON-ответом и не должны раскрывать raw exception dump.
