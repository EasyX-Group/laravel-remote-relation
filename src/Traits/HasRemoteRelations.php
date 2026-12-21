<?php

declare(strict_types=1);

namespace EasyX\RemoteRelation\Traits;

use EasyX\RemoteRelation\Relations\BelongsToRemote;
use Illuminate\Support\Str;

trait HasRemoteRelations
{
    public function belongsToRemote(
        string $related,
        ?string $foreignKey = null,
        ?string $ownerKey = null,
        ?string $relation = null,
    ): BelongsToRemote {
        $relation ??= $this->guessBelongsToRemoteRelation();
        $instance = $this->newRelatedInstance($related);

        $foreignKey ??= Str::snake($relation) . '_' . $instance->getKeyName();
        $ownerKey ??= $instance->getKeyName();

        return new BelongsToRemote(
            $instance->newQuery(), $this, $foreignKey, $ownerKey, $relation
        );
    }

    protected function guessBelongsToRemoteRelation(): string
    {
        return debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2]['function'];
    }
}
