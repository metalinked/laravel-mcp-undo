<?php

namespace Metalinked\McpUndo;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use LogicException;

/**
 * Shortcuts for the usual writes inside record(). Anything else the callback writes is
 * recorded too.
 */
class Recorder
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $class
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    public function create(string $class, array $attributes): Model
    {
        $model = (new $class)->fill($attributes);
        $model->save();

        return $model;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $model, array $attributes): bool
    {
        return $model->fill($attributes)->save();
    }

    /**
     * Save the model. Returns false when a model event cancelled the save.
     */
    public function save(Model $model): bool
    {
        return $model->save();
    }

    /**
     * Delete the model (a soft delete if the model uses them, unless forced).
     */
    public function delete(Model $model, bool $force = false): bool
    {
        return (bool) ($force ? $model->forceDelete() : $model->delete());
    }

    /**
     * Restore a soft deleted model.
     */
    public function restore(Model $model): bool
    {
        if (! method_exists($model, 'restore')) {
            throw new LogicException($model::class.' does not use soft deletes.');
        }

        return (bool) $model->restore();
    }

    /**
     * Same as $model->relation()->sync($ids), pivot attributes included.
     *
     * @param  mixed  $ids
     */
    public function sync(Model $model, string $relation, $ids, bool $detaching = true): void
    {
        $model->{$relation}()->sync($ids, $detaching);
    }

    /**
     * Anything else done to a relation: attach, detach, updateExistingPivot...
     *
     * @param  Closure(BelongsToMany): mixed  $callback
     */
    public function pivot(Model $model, string $relation, Closure $callback): void
    {
        $callback($model->{$relation}());
    }
}
