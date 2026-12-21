# Laravel Remote Relation

Eloquent-модели и связи поверх REST API. URL коллекции задаётся в `$url`:

```php
final class User extends RemoteModel
{
    protected $url = 'http://users-service/api/v1/users';
}
```

## REST-контракт

Сервис-источник обязан реализовать:

| Метод  | URL                 | Назначение            |
|--------|---------------------|-----------------------|
| GET    | `{collection}`      | список + фильтры      |
| GET    | `{collection}/{id}` | одна запись           |
| POST   | `{collection}`      | создание              |
| PATCH  | `{collection}/{id}` | частичное обновление  |
| DELETE | `{collection}/{id}` | удаление              |

`{collection}` — значение `$url`, например `.../api/v1/users`.

### Фильтры, сортировка, пагинация, поля

```
GET /users?filter[email]=a@b.c
            &filter[id][]=1&filter[id][]=2
            &filter[age][gte]=18
            &filter[deleted_at][null]=1
            &fields[users]=id,email
            &sort=-created_at,name
            &page[number]=1&page[size]=15
```

| Eloquent | Query |
|---|---|
| `where('age', 18)` | `filter[age]=18` |
| `where('age', '!=', 18)` | `filter[age][ne]=18` |
| `where('age', '>=', 18)` | `filter[age][gte]=18` |
| `where('age', '>', 18)` / `<`, `<=` | `filter[age][gt]` / `lt` / `lte` |
| `whereIn('id', [1, 2])` | `filter[id][]=1&filter[id][]=2` |
| `whereNotIn('id', [1, 2])` | `filter[id][not_in][]=1...` |
| `whereLike('name', 'Ив%')` | `filter[name][like]=Ив%` |
| `whereNull('deleted_at')` | `filter[deleted_at][null]=1` |
| `whereNotNull('deleted_at')` | `filter[deleted_at][not_null]=1` |
| `whereBetween('age', [18, 65])` | `filter[age][between]=18,65` |
| `whereDate('created_at', '2024-01-01')` | `filter[created_at][date]=2024-01-01` |
| `select('id', 'email')` | `fields[users]=id,email` |

`OR` и `NOT`-группы (`orWhere`, `whereNot` с замыканием) не поддерживаются: плоский
`filter[...]` не выражает вложенную логику. `whereNot` с одним условием работает через
инверсию оператора.

`page[number]`, `page[size]` — пагинация (1-based). `paginate()` берёт `meta.total`
из ответа.

### Ответы

Одна запись:

```json
{ "data": { "id": 18, "email": "a@b.c" } }
```

Список:

```json
{
  "data": [
    { "id": 18, "email": "a@b.c" },
    { "id": 19, "email": "d@e.f" }
  ],
  "meta": { "page": 1, "size": 15, "total": 2 }
}
```

`DELETE` — `204 No Content`. Ошибки — `4xx/5xx` с телом:

```json
{ "message": "Not found", "errors": { "id": ["Not found"] } }
```

Поля `data` могут быть опущены — пакет принимает и «голый» объект/массив.

### Запись

`POST` и `PATCH` принимают объект атрибутов:

```json
{ "email": "a@b.c", "name": "Иван" }
```

`POST` возвращает созданный объект, `PATCH` — обновлённый. Если тело пустое, модель
остаётся с локальными атрибутами.

## Eloquent

```php
User::find(18);                         // GET /users/18
User::where('id', 18)->first();         // GET /users/18 (pk — идентификатор ресурса)
User::where('email', 'a@b.c')->first(); // GET /users?filter[email]=a%40b.c&page[size]=1
User::whereIn('id', [1, 2])->get();     // GET /users?filter[id][]=1&filter[id][]=2
User::orderBy('name')->forPage(2, 15)->get();

User::create([...]);                    // POST /users
$user->update([...]);                   // PATCH /users/18
$user->delete();                        // DELETE /users/18
User::where('id', 18)->update([...]);   // get + PATCH каждого
User::where('id', 18)->delete();        // get + DELETE каждого
```

Связи:

```php
$beneficiary->user;                     // GET /users/18
Beneficiary::with('user')->get();       // GET /users/{id} на каждого (belongsTo = один ресурс)
```

## Ограничения

Нет SQL — значит, нет `join`, `whereHas`, `groupBy`, `union`, `lock`, `selectRaw`,
`insert`, `upsert`, `truncate`. Они кидают `LogicException`, а не молча уходят в
локальную БД.

`with()` / `withCount()` внутри `Builder` не поддерживаются: для вложенных данных
нужен `include`-контракт, которого пока нет. `BelongsToRemote` при этом работает:
`belongsTo` — это один ресурс, поэтому он ходит на `GET {collection}/{id}`.
При eager loading это N запросов, по одному на модель. `cursorPaginate()` не
поддерживается — используйте `paginate()`.

`increment()` / `decrement()`, `sum()` / `avg()` / `min()` / `max()` работают через
`get()` и изменение моделей по одной, то есть без batch-эндпоинтов.
