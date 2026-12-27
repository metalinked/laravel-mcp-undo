<?php

namespace Metalinked\McpUndo;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use Throwable;

/**
 * Finds the application's records behind the rows of a change, also when they were written
 * without a model: with the query builder, or by the database through a foreign key.
 */
final class Models
{
    /** @var array<string, list<class-string<Model>>> The classes in app/Models, by path */
    private static array $classes = [];

    /**
     * Each record once, as it is now, or as it was if it is gone.
     *
     * @param  list<Entry>  $entries
     * @return Collection<int, Model>
     */
    public static function behind(array $entries): Collection
    {
        $wanted = $tables = [];

        foreach ($entries as $entry) {
            $values = $entry->data['before'] ?? $entry->data['after'];

            if ($entry->model) {
                $wanted[] = [$entry->model, $entry->data['id'], $values];

                continue;
            }

            if ($relation = $entry->data['relation'] ?? null) {
                $wanted[] = [Snapshot::newModel($relation['model']), $relation['id'], null];
            }

            foreach ($tables[$entry->table->id()] ??= self::of($entry->table) as $model) {
                $values = [...$entry->data['key'] ?? [], ...$values];

                // The row can be known by something else than the key of its model
                if (! isset($values[$model->getKeyName()]) && ! $entry->isKeyless()) {
                    $values = [...$values, ...$entry->current() ?? []];
                }

                $wanted[] = [$model, $values[$model->getKeyName()] ?? null, $values];
            }
        }

        $found = self::find($wanted);
        $records = [];

        foreach ($wanted as $i => [$model, $id, $values]) {
            $key = $id === null ? $i : $model::class.'|'.$id;

            if ($record = $records[$key] ?? $found[$key] ?? null) {
                $records[$key] = $record;
            } elseif ($values !== null) {
                $records[$key] = $model->newInstance()->setRawAttributes($id === null ? $values : [$model->getKeyName() => $id, ...$values], true);
            }
        }

        return new Collection(array_values($records));
    }

    /**
     * @param  list<array{Model, mixed, array<string, mixed>|null}>  $wanted
     * @return array<string, Model>
     */
    private static function find(array $wanted): array
    {
        $models = $ids = $found = [];

        foreach ($wanted as [$model, $id]) {
            if ($id !== null) {
                $models[$model::class] = $model;
                $ids[$model::class][(string) $id] = $id;
            }
        }

        foreach ($models as $class => $model) {
            $name = $model->getKeyName();
            $table = Table::of($model->getConnection(), $model->getTable());

            foreach (array_chunk($ids[$class], 500) as $chunk) {
                // Locked, because without it MySQL answers with the rows as they were when the transaction began
                $records = $model->newQueryWithoutScopes()->useWritePdo()->lockForUpdate()
                    ->whereIn($model->getQualifiedKeyName(), array_map(fn (mixed $id) => $table->writable([$name => $id])[$name], $chunk))
                    ->get();

                foreach ($records as $record) {
                    $found[$class.'|'.Stream::contents($record->getRawOriginal($name))] = $record;
                }
            }
        }

        return $found;
    }

    /**
     * The models of a table, among those in app/Models and in the morph map. When some extend
     * others only the first is here: nothing says which of them a row is.
     *
     * @return list<Model>
     */
    private static function of(Table $table): array
    {
        $models = self::ofTable($table->connection->getName(), $table->name);

        return array_values(array_filter($models, fn (Model $model) => ! array_filter($models, fn (Model $other) => is_subclass_of($model, $other::class))));
    }

    /**
     * All of them, also those that extend others.
     *
     * @return list<Model>
     */
    public static function ofTable(string $connection, string $table): array
    {
        $models = [];

        foreach (array_unique([...self::classes(), ...array_values(Relation::morphMap())]) as $class) {
            try {
                $model = new $class;

                if ($model->getTable() === $table && $model->getConnection()->getName() === $connection) {
                    $models[] = $model;
                }
            } catch (Throwable) {
                // For example, a constructor that needs arguments
            }
        }

        return $models;
    }

    /**
     * Where Laravel itself looks for them, in model:prune.
     *
     * @return list<class-string<Model>>
     */
    private static function classes(): array
    {
        $path = app_path('Models');

        if (isset(self::$classes[$path])) {
            return self::$classes[$path];
        }

        $classes = [];

        foreach (is_dir($path) ? File::allFiles($path) : [] as $file) {
            try {
                $class = app()->getNamespace().'Models\\'.str_replace(['/', '\\', '.php'], ['\\', '\\', ''], $file->getRelativePathname());

                if ($file->getExtension() === 'php' && is_subclass_of($class, Model::class) && (new ReflectionClass($class))->isInstantiable()) {
                    $classes[] = $class;
                }
            } catch (Throwable) {
                // For example, a model of a package that is not installed here
            }
        }

        return self::$classes[$path] = $classes;
    }
}
