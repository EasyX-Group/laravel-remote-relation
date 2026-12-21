<?php

declare(strict_types=1);

namespace EasyX\RemoteRelation;

use Illuminate\Database\Eloquent\Builder as LaravelBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Http;
use LogicException;

class Builder extends LaravelBuilder
{
    protected array $filters = [];
    protected array $sorts = [];
    protected ?array $columns = null;
    protected array $meta = [];
    protected bool $empty = false;
    protected ?int $pageSize = null;
    protected ?int $pageNumber = null;
    protected ?int $offset = null;

    public function setModel(Model $model)
    {
        $this->model = $model; // без from($model->getTable()): там URL
        return $this;
    }

    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        if ($column instanceof \Closure) {
            throw new LogicException('Closure groups are not supported by the REST contract.');
        }

        if (is_array($column)) {
            foreach ($column as $key => $item) {
                $this->where($key, '=', $item);
            }

            return $this;
        }

        if ($boolean !== 'and') {
            throw new LogicException('OR filters are not supported by the REST contract.');
        }

        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        $operator = strtolower((string) $operator);

        if ($value === null && $operator === '=') {
            $operator = 'null';
        }

        if (in_array($operator, ['in', 'not in'], true)) {
            $this->filters[] = [$column, $operator, array_values((array) $value)];

            return $this;
        }

        if (in_array($operator, ['between', 'not between'], true)) {
            $values = is_array($value) ? array_values($value) : iterator_to_array($value);

            if (count($values) !== 2) {
                throw new \InvalidArgumentException('where between expects exactly two values.');
            }

            $this->filters[] = [$column, $operator, $values];

            return $this;
        }

        if (! in_array($operator, ['=', '!=', '<>', '>', '>=', '<', '<=', 'like', 'not like', 'null'], true)) {
            throw new LogicException("Unsupported filter operator '{$operator}'.");
        }

        $this->filters[] = [$column, $operator === '<>' ? '!=' : $operator, $value];

        return $this;
    }

    public function whereNot($column, $operator = null, $value = null, $boolean = 'and')
    {
        if ($boolean !== 'and' || $column instanceof \Closure) {
            throw new LogicException('NOT/OR groups are not supported by the REST contract.');
        }

        if (is_array($column)) {
            foreach ($column as $key => $item) {
                $this->whereNot($key, '=', $item);
            }

            return $this;
        }

        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        $operator = strtolower((string) $operator);

        if ($value === null && $operator === '=') {
            return $this->whereNotNull($column);
        }

        if ($value === null && $operator === '!=') {
            return $this->whereNull($column);
        }

        if ($operator === 'in') {
            return $this->whereNotIn($column, (array) $value);
        }

        if ($operator === 'not in') {
            return $this->whereIn($column, (array) $value);
        }

        if ($operator === 'between') {
            return $this->whereNotBetween($column, (array) $value);
        }

        if ($operator === 'not between') {
            return $this->whereBetween($column, (array) $value);
        }

        $negated = [
            '=' => '!=', '!=' => '=', '<>' => '=',
            '>' => '<=', '>=' => '<', '<' => '>=', '<=' => '>',
            'like' => 'not like', 'not like' => 'like',
        ][$operator] ?? null;

        if ($negated === null) {
            throw new LogicException("Cannot negate operator '{$operator}'.");
        }

        return $this->where($column, $negated, $value);
    }

    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        if ($boolean !== 'and') {
            throw new LogicException('OR filters are not supported by the REST contract.');
        }

        $values = $values instanceof \Illuminate\Contracts\Support\Arrayable
            ? $values->toArray()
            : (array) $values;

        if ($values === [] && ! $not) {
            $this->empty = true;

            return $this;
        }

        $this->filters[] = [$column, $not ? 'not in' : 'in', array_values($values)];

        return $this;
    }

    public function whereNotIn($column, $values, $boolean = 'and')
    {
        return $this->whereIn($column, $values, $boolean, true);
    }

    public function whereNull($column, $boolean = 'and', $not = false)
    {
        if ($boolean !== 'and') {
            throw new LogicException('OR filters are not supported by the REST contract.');
        }

        $this->filters[] = [$column, $not ? 'not null' : 'null', null];

        return $this;
    }

    public function whereNotNull($column, $boolean = 'and')
    {
        return $this->whereNull($column, $boolean, true);
    }

    public function whereBetween($column, iterable $values, $boolean = 'and', $not = false)
    {
        if ($boolean !== 'and') {
            throw new LogicException('OR filters are not supported by the REST contract.');
        }

        $values = is_array($values) ? array_values($values) : iterator_to_array($values);

        if (count($values) !== 2) {
            throw new \InvalidArgumentException('whereBetween expects exactly two values.');
        }

        $this->filters[] = [$column, $not ? 'not between' : 'between', $values];

        return $this;
    }

    public function whereNotBetween($column, iterable $values, $boolean = 'and')
    {
        return $this->whereBetween($column, $values, $boolean, true);
    }

    public function whereLike($column, $value, $caseSensitive = false, $boolean = 'and')
    {
        if ($boolean !== 'and') {
            throw new LogicException('OR filters are not supported by the REST contract.');
        }

        $this->filters[] = [$column, $caseSensitive ? 'like_case' : 'like', $value];

        return $this;
    }

    public function whereNotLike($column, $value, $caseSensitive = false, $boolean = 'and')
    {
        if ($boolean !== 'and') {
            throw new LogicException('OR filters are not supported by the REST contract.');
        }

        $this->filters[] = [$column, $caseSensitive ? 'not_like_case' : 'not like', $value];

        return $this;
    }

    public function whereDate($column, $operator, $value = null, $boolean = 'and')
    {
        if (func_num_args() === 2) {
            [$value, $operator] = [$operator, '='];
        }

        $operator = (string) $operator;

        if (! in_array($operator, ['=', '!=', '>', '>=', '<', '<='], true)) {
            throw new LogicException("Unsupported whereDate operator '{$operator}'.");
        }

        if ($boolean !== 'and') {
            throw new LogicException('OR filters are not supported by the REST contract.');
        }

        $this->filters[] = [$column, 'date', ['operator' => $operator, 'value' => $value]];

        return $this;
    }

    public function whereKey($id)
    {
        if ($id instanceof Model) {
            $id = $id->getKey();
        }

        if (is_array($id) || $id instanceof \Illuminate\Contracts\Support\Arrayable) {
            return $this->whereIn($this->model->getKeyName(), $id);
        }

        return $this->where($this->model->getKeyName(), $id);
    }

    public function orWhere($column, $operator = null, $value = null)
    {
        throw new LogicException('OR filters are not supported by the REST contract.');
    }

    public function find($id, $columns = ['*'])
    {
        if ($id instanceof Model) {
            $id = $id->getKey();
        }

        $columns = is_array($columns) ? $columns : [$columns];

        if ($columns !== ['*']) {
            $this->columns = $columns;
        }

        if (is_array($id) || $id instanceof \Illuminate\Contracts\Support\Arrayable) {
            return $this->whereKey($id)->get($columns);
        }

        return $this->fetchItem($id);
    }

    public function select($columns = ['*'])
    {
        $columns = is_array($columns) ? $columns : func_get_args();
        $this->columns = $columns === ['*'] ? null : $columns;

        return $this;
    }

    public function addSelect($columns)
    {
        $columns = is_array($columns) ? $columns : func_get_args();

        if (in_array('*', $columns, true)) {
            $this->columns = null;

            return $this;
        }

        $this->columns = array_values(array_unique([
            ...($this->columns ?? []),
            ...$columns,
        ]));

        return $this;
    }

    public function with($relations, $callback = null)
    {
        return parent::with($relations, $callback);
    }

    public function withCount($relations)
    {
        if ($relations === [] || $relations === null) {
            return $this;
        }

        throw new LogicException('withCount() is not supported by the REST contract.');
    }

    public function orderBy($column, $direction = 'asc')
    {
        $this->sorts[] = strtolower((string) $direction) === 'desc' ? '-' . $column : $column;

        return $this;
    }

    public function orderByDesc($column)
    {
        return $this->orderBy($column, 'desc');
    }

    public function latest($column = 'created_at')
    {
        return $this->orderBy($column, 'desc');
    }

    public function oldest($column = 'created_at')
    {
        return $this->orderBy($column, 'asc');
    }

    public function limit($value)
    {
        $this->pageSize = $value === null ? null : max(1, (int) $value);

        return $this;
    }

    public function take($value)
    {
        return $this->limit($value);
    }

    public function offset($value)
    {
        $this->offset = $value === null ? null : max(0, (int) $value);

        return $this;
    }

    public function forPage($page, $perPage = 15)
    {
        $this->pageNumber = max(1, (int) $page);

        return $this->limit($perPage);
    }

    public function get($columns = ['*'])
    {
        $columns = is_array($columns) ? $columns : [$columns];

        if ($columns !== ['*']) {
            $this->columns = $columns;
        }

        if ($this->empty) {
            return $this->model->newCollection();
        }

        if (($id = $this->identity()) !== null) {
            $model = $this->fetchItem($id);
            $models = $model ? [$model] : [];
        } else {
            $models = $this->fetchCollection()->all();
        }

        if ($models !== []) {
            $models = $this->eagerLoadRelations($models);
        }

        return $this->model->newCollection($models);
    }

    public function paginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null, $total = null)
    {
        $page = $page ?: Paginator::resolveCurrentPage($pageName);
        $total = value($total);
        $perPage = value($perPage, $total) ?: $this->model->getPerPage();

        $this->forPage($page, $perPage);
        $results = $this->get($columns);
        $total ??= $this->meta['total'] ?? $results->count();

        return new LengthAwarePaginator($results, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    public function simplePaginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null)
    {
        $page = $page ?: Paginator::resolveCurrentPage($pageName);
        $perPage = $perPage ?: $this->model->getPerPage();

        $this->forPage($page, $perPage + 1);

        return new Paginator($this->get($columns), $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    public function cursorPaginate($perPage = null, $columns = ['*'], $cursorName = 'cursor', $cursor = null)
    {
        throw new LogicException('cursorPaginate() is not supported; use paginate().');
    }

    public function count($columns = '*'): int
    {
        $columns = $columns === '*' ? ['*'] : (is_array($columns) ? $columns : [$columns]);

        [$size, $number, $offset] = [$this->pageSize, $this->pageNumber, $this->offset];
        [$this->pageSize, $this->pageNumber, $this->offset] = [null, null, null];

        try {
            return $this->get($columns)->count();
        } finally {
            [$this->pageSize, $this->pageNumber, $this->offset] = [$size, $number, $offset];
        }
    }

    public function exists(): bool
    {
        return $this->first() !== null;
    }

    public function pluck($column, $key = null)
    {
        return $this->get($key === null ? [$column] : [$column, $key])->pluck($column, $key);
    }

    public function sum($column)
    {
        return $this->get([$column])->sum($column);
    }

    public function avg($column)
    {
        return $this->get([$column])->avg($column);
    }

    public function average($column)
    {
        return $this->avg($column);
    }

    public function min($column)
    {
        return $this->get([$column])->min($column);
    }

    public function max($column)
    {
        return $this->get([$column])->max($column);
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $models = $this->allModels();

        foreach ($models as $model) {
            $model->setAttribute($column, (float) $model->getAttribute($column) + $amount);
            $model->forceFill($extra)->save();
        }

        return $models->count();
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        return $this->increment($column, -$amount, $extra);
    }

    public function update(array $values)
    {
        $models = $this->allModels();
        $models->each->update($values);

        return $models->count();
    }

    public function delete()
    {
        $models = $this->allModels();
        $models->each->delete();

        return $models->count();
    }

    public function toBase()
    {
        throw new LogicException('RemoteModel has no SQL query.');
    }

    public function __call($method, $parameters)
    {
        throw new LogicException("RemoteBuilder does not support {$method}().");
    }

    protected function enforceOrderBy()
    {
        if ($this->sorts === []) {
            $this->orderBy($this->model->getKeyName());
        }
    }

    protected function fetchItem(mixed $id): ?Model
    {
        $params = $this->columns === null
            ? []
            : ["fields[{$this->resourceName()}]" => implode(',', $this->columns)];

        $response = Http::acceptJson()
            ->timeout(3)
            ->get(rtrim($this->model->getRemoteUrl(), '/') . '/' . rawurlencode((string) $id), $params);

        if ($response->notFound()) {
            return null;
        }

        $response->throw();
        $data = $this->payload($response);

        return is_array($data) ? $this->hydrateRow($data) : null;
    }

    protected function fetchCollection(): EloquentCollection
    {
        $response = Http::acceptJson()
            ->timeout(3)
            ->get($this->model->getRemoteUrl(), $this->params())
            ->throw();

        $json = $response->json();
        $this->meta = is_array($json) ? ($json['meta'] ?? []) : [];
        $data = is_array($json) && array_key_exists('data', $json) ? $json['data'] : $json;
        $rows = is_array($data) && array_is_list($data) ? $data : [];

        return $this->model->newCollection(array_map(
            fn (array $row) => $this->hydrateRow($row),
            $rows,
        ));
    }

    protected function hydrateRow(array $row): Model
    {
        $model = $this->model->newFromBuilder($row);

        if ($this->columns !== null && $this->columns !== ['*']) {
            $model->setRawAttributes(
                array_intersect_key($model->getAttributes(), array_flip($this->columns)),
                true,
            );
        }

        return $model;
    }

    protected function allModels(): EloquentCollection
    {
        $columns = $this->columns;
        $this->columns = null;

        try {
            return $this->get();
        } finally {
            $this->columns = $columns;
        }
    }

    protected function payload(Response $response): mixed
    {
        $json = $response->json();

        return is_array($json) && array_key_exists('data', $json) ? $json['data'] : $json;
    }

    protected function identity(): mixed
    {
        if (count($this->filters) !== 1) {
            return null;
        }

        [$column, $operator, $value] = $this->filters[0];

        return $column === $this->model->getKeyName() && $operator === '=' && is_scalar($value)
            ? $value
            : null;
    }

    protected function params(): array
    {
        $params = [];

        foreach ($this->filters as [$column, $operator, $value]) {
            $key = "filter[{$column}]";

            switch ($operator) {
                case '=':
                    $params[$key] = $value;
                    break;
                case '!=':
                    $params["{$key}[ne]"] = $value;
                    break;
                case '>':
                    $params["{$key}[gt]"] = $value;
                    break;
                case '>=':
                    $params["{$key}[gte]"] = $value;
                    break;
                case '<':
                    $params["{$key}[lt]"] = $value;
                    break;
                case '<=':
                    $params["{$key}[lte]"] = $value;
                    break;
                case 'like':
                    $params["{$key}[like]"] = $value;
                    break;
                case 'like_case':
                    $params["{$key}[like_case]"] = $value;
                    break;
                case 'not like':
                    $params["{$key}[not_like]"] = $value;
                    break;
                case 'not_like_case':
                    $params["{$key}[not_like_case]"] = $value;
                    break;
                case 'in':
                    $params[$key] = $value;
                    break;
                case 'not in':
                    $params["{$key}[not_in]"] = $value;
                    break;
                case 'between':
                    $params["{$key}[between]"] = implode(',', $value);
                    break;
                case 'not between':
                    $params["{$key}[not_between]"] = implode(',', $value);
                    break;
                case 'null':
                    $params["{$key}[null]"] = 1;
                    break;
                case 'not null':
                    $params["{$key}[not_null]"] = 1;
                    break;
                case 'date':
                    if (($value['operator'] ?? '=') === '=') {
                        $params["{$key}[date]"] = $value['value'];
                    } else {
                        $token = [
                            '!=' => 'ne',
                            '>' => 'gt',
                            '>=' => 'gte',
                            '<' => 'lt',
                            '<=' => 'lte',
                        ][$value['operator']];

                        $params["{$key}[date][{$token}]"] = $value['value'];
                    }
                    break;
            }
        }

        if ($this->sorts !== []) {
            $params['sort'] = implode(',', $this->sorts);
        }

        if ($this->columns !== null) {
            $params["fields[{$this->resourceName()}]"] = implode(',', $this->columns);
        }

        if ($this->pageSize !== null) {
            if ($this->offset !== null && $this->offset % $this->pageSize !== 0) {
                throw new LogicException('offset() must be a multiple of limit() for page-based pagination.');
            }

            $params['page[size]'] = $this->pageSize;
            $params['page[number]'] = $this->pageNumber
                ?? ($this->offset !== null ? intdiv($this->offset, $this->pageSize) + 1 : 1);
        } elseif ($this->offset !== null) {
            throw new LogicException('offset() requires limit() or forPage().');
        }

        return $params;
    }

    protected function resourceName(): string
    {
        $path = parse_url($this->model->getRemoteUrl(), PHP_URL_PATH) ?: '';

        return basename(rtrim($path, '/'));
    }
}
