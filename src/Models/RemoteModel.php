<?php

declare(strict_types=1);

namespace EasyX\RemoteRelation\Models;

use EasyX\RemoteRelation\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;

abstract class RemoteModel extends Model
{
    public $timestamps = false;
    public $incrementing = false;
    protected $guarded = [];

    /**
     * URL коллекции ресурса, например http://users-service/api/v1/users.
     */
    protected $url = '';

    public function newEloquentBuilder($query): Builder
    {
        return new Builder($query);
    }

    public function newQuery()
    {
        return $this->newQueryWithoutScopes(); // global scopes — это SQL
    }

    public function getRemoteUrl(): string
    {
        return (string) $this->url;
    }

    public function getTable()
    {
        return $this->getRemoteUrl(); // совместимость с Eloquent-интернами
    }

    protected function performInsert(EloquentBuilder $query)
    {
        if ($this->fireModelEvent('creating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $this->hydrateRemote($this->request('post', $this->getRemoteUrl(), $this->getAttributes()));

        $this->exists = true;
        $this->wasRecentlyCreated = true;
        $this->fireModelEvent('created', false);

        return true;
    }

    protected function performUpdate(EloquentBuilder $query)
    {
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $dirty = $this->getDirty();

        if ($dirty === []) {
            return true;
        }

        $this->hydrateRemote($this->request('patch', $this->remoteUrlForKey($this->getKey()), $dirty));

        $this->syncChanges();
        $this->fireModelEvent('updated', false);

        return true;
    }

    protected function performDeleteOnModel()
    {
        $this->request('delete', $this->remoteUrlForKey($this->getKey()));

        $this->exists = false;
    }

    protected function remoteUrlForKey(mixed $key): string
    {
        return rtrim($this->getRemoteUrl(), '/') . '/' . $key;
    }

    protected function hydrateRemote(?array $data): void
    {
        if ($data !== null) {
            $this->forceFill($data);
        }
    }

    protected function request(string $method, string $url, array $payload = []): ?array
    {
        $response = Http::acceptJson()->timeout(3)->{$method}($url, $payload)->throw();
        $json = $response->json();

        return is_array($json) ? ($json['data'] ?? $json) : null;
    }
}
