<?php

declare(strict_types=1);

namespace EasyX\RemoteRelation\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Http;
use LogicException;

class BelongsToRemote extends Relation
{
    protected array $eagerKeys = [];

    protected ?array $selected = null;

    public function __construct(
        Builder $query,
        Model $child,
        protected string $foreignKey,
        protected string $ownerKey,
        protected string $relationName,
    ) {
        parent::__construct($query, $child);
    }

    public function addConstraints(): void
    {
        if (! static::$constraints) {
            return; // eager-режим: ключи собирает addEagerConstraints()
        }

        $key = $this->parent->getAttribute($this->foreignKey);

        if ($key !== null) {
            // Чтобы $beneficiary->user()->first() не уходил в корень коллекции:
            // ограничение должно жить в query, а не только в getResults().
            $this->query->where($this->ownerKey, '=', $key);
        }
    }

    public function addEagerConstraints(array $models): void
    {
        $this->eagerKeys = collect($models)
            ->map(fn (Model $model) => $model->getAttribute($this->foreignKey))
            ->filter(fn ($key) => $key !== null)
            ->unique()
            ->values()
            ->all();
    }

    public function getEager(): EloquentCollection
    {
        return $this->fetch($this->eagerKeys);
    }

    public function initRelation(array $models, $relation): array
    {
        foreach ($models as $model) {
            $model->setRelation($relation, null);
        }

        return $models;
    }

    public function match(array $models, EloquentCollection $results, $relation): array
    {
        $dictionary = $results->keyBy($this->ownerKey);

        foreach ($models as $model) {
            $model->setRelation(
                $relation,
                $dictionary->get($model->getAttribute($this->foreignKey)),
            );
        }

        return $models;
    }

    public function getResults(): ?Model
    {
        $key = $this->parent->getAttribute($this->foreignKey);

        return $key === null ? null : $this->fetch([$key])->first();
    }

    /**
     * Прямой вызов $beneficiary->user()->first() не должен уходить в query.
     */
    public function first($columns = ['*'])
    {
        if ($columns !== ['*']) {
            $this->selected = is_array($columns) ? $columns : func_get_args();
        }

        return $this->applySelected($this->getResults());
    }

    public function get($columns = ['*'])
    {
        if ($columns !== ['*']) {
            $this->selected = is_array($columns) ? $columns : func_get_args();
        }

        $key = $this->parent->getAttribute($this->foreignKey);

        if ($key === null) {
            return $this->related->newCollection();
        }

        return $this->fetch([$key])->each(fn (Model $model) => $this->applySelected($model));
    }

    public function select($columns = ['*'])
    {
        $this->selected = is_array($columns) ? $columns : func_get_args();

        return $this;
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        throw new LogicException('Remote relations do not support whereHas()/has().');
    }

    protected function fetch(array $keys): EloquentCollection
    {
        $keys = array_values(array_unique(array_filter($keys, fn ($key) => $key !== null)));
        $models = [];

        foreach ($keys as $key) {
            $response = Http::acceptJson()
                ->timeout(3)
                ->get(rtrim($this->related->getRemoteUrl(), '/') . '/' . rawurlencode((string) $key));

            if ($response->notFound()) {
                continue;
            }

            $response->throw();
            $json = $response->json();
            $data = is_array($json) && array_key_exists('data', $json) ? $json['data'] : $json;

            if (is_array($data) && array_is_list($data)) {
                $data = $data[0] ?? null;
            }

            if (is_array($data)) {
                $models[] = $this->related->newFromBuilder($data);
            }
        }

        return $this->related->newCollection($models);
    }

    protected function applySelected(?Model $model): ?Model
    {
        if ($model === null || $this->selected === null || $this->selected === ['*']) {
            return $model;
        }

        $model->setRawAttributes(
            array_intersect_key($model->getAttributes(), array_flip($this->selected)),
            true,
        );

        return $model;
    }
}
