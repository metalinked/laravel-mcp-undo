<?php

namespace Metalinked\McpUndo;

use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;

/**
 * Finds what points at a record, so that undoing its creation does not take other people's
 * work with it. It looks at the database's foreign keys and at the model's relations.
 */
final class References
{
    /**
     * @param  array<string, list<array<string, mixed>>>  $leaving  Keys, by table, of the rows that the same undo deletes
     */
    public function __construct(private array $leaving) {}

    /**
     * The tables that have rows pointing at this one.
     *
     * @return list<string>
     */
    public function to(Entry $entry, array $row): array
    {
        return array_values(array_unique([...$this->byForeignKey($entry, $row), ...$this->byRelation($entry)]));
    }

    /**
     * @return list<string>
     */
    private function byForeignKey(Entry $entry, array $row): array
    {
        $found = [];

        foreach ($entry->table->referencedBy() as $foreign) {
            $table = Table::of($entry->table->connection, $foreign['table']);
            $values = array_map(fn (string $column) => $row[$column] ?? null, $foreign['foreign_columns']);

            if (Snapshot::isIgnoredTable($table->name) || in_array(null, $values, true)) {
                continue;
            }

            $query = $table->query()->where(array_combine($foreign['columns'], $values));

            if ($table->hasColumn('deleted_at')) {
                $query->whereNull('deleted_at');
            }

            // A record that points at itself
            if ($table->id() === $entry->table->id() && $table->key()) {
                $this->except($query, [$table->keyOf($row)]);
            }

            if ($this->finds($this->except($query, $this->leaving[$table->name] ?? []))) {
                $found[] = $table->name;
            }
        }

        return $found;
    }

    // Many apps have no foreign keys, and polymorphic relations never do
    private function byRelation(Entry $entry): array
    {
        if (! $entry->model) {
            return [];
        }

        $model = $entry->currentModel();
        $found = [];

        foreach (Snapshot::relationNames($model, HasOneOrMany::class, BelongsToMany::class) as $name) {
            try {
                $relation = $model->{$name}();
            } catch (ClassMorphViolationException) {
                // Polymorphic, and the model is not in the enforced morph map: nothing can point at it
                continue;
            }

            $isPivot = $relation instanceof BelongsToMany;
            $table = $isPivot ? $relation->getTable() : $relation->getRelated()->getTable();

            if (Snapshot::isIgnoredTable($table)) {
                continue;
            }

            if ($isPivot) {
                $query = $relation->newPivotQuery();
            } else {
                $related = $relation->getRelated();
                $query = $relation->getQuery()->withoutGlobalScopes();

                if (in_array(SoftDeletes::class, class_uses_recursive($related), true)) {
                    $query->whereNull($related->getQualifiedDeletedAtColumn());
                }

                $query = $query->toBase();
            }

            if ($this->finds($this->except($query, $this->leaving[$table] ?? []))) {
                $found[] = $table;
            }
        }

        return $found;
    }

    // Locked, to see also what others added after this transaction began
    private function finds(Builder $query): bool
    {
        // latestOfMany() adds its join at the last moment
        $query->applyBeforeQueryCallbacks();

        // PostgreSQL cannot lock a join with a group, and there it is not needed
        if (! $query->joins || ! $query->getConnection() instanceof PostgresConnection) {
            $query->lockForUpdate();
        }

        return $query->useWritePdo()->first() !== null;
    }

    /**
     * @param  list<array<string, mixed>>  $keys
     */
    private function except(Builder $query, array $keys): Builder
    {
        return $keys ? $query->whereNot(function (Builder $query) use ($keys) {
            foreach ($keys as $key) {
                $query->orWhere(fn (Builder $query) => $query->where($key));
            }
        }) : $query;
    }
}
