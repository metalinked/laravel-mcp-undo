<?php

namespace Metalinked\McpUndo;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Models\Change;
use Throwable;

/**
 * Whether a user may undo a change, by the application's own policies and global scopes.
 *
 * A tool also writes what its user could not, such as the stock of a product when they place
 * an order. So what the user was allowed to do is noted with the change, and only that is
 * asked again before the undo.
 */
final class Access
{
    // Policies can query the database, and a mass update can touch hundreds of rows
    private const CHECKS = 100;

    public function __construct(private Authenticatable $user) {}

    /**
     * Note in each entry what the policies and scopes said when it was written.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    public function note(array $entries): array
    {
        $checks = 0;
        $last = [];

        foreach ($entries as $i => $data) {
            if (! isset($data['model']) && ! isset($data['relation'])) {
                continue;
            }

            $entry = new Entry($data);
            [$ability, $class] = $this->ability($entry);
            $kind = "$ability $class";

            if (! app(Gate::class)->getPolicyFor($class)) {
                $allowed = false;
            } elseif ($checks++ < self::CHECKS || ! isset($last[$kind])) {
                $allowed = $last[$kind] = $this->allows($ability, $entry);
            } else {
                $allowed = $last[$kind];
            }

            if ($allowed) {
                $entries[$i]['can'] = $ability;
            }

            if ($entry->model && $entry->isCreation() && self::isScoped($entry->model)) {
                $entries[$i]['scoped'] = self::visible($entry->model, [$data['id']]) !== [];
            }
        }

        return $entries;
    }

    /**
     * @param  list<Entry>  $entries
     */
    public function assertAllowed(array $entries): void
    {
        foreach ($entries as $entry) {
            if (isset($entry->data['can']) && ! $this->allows($entry->data['can'], $entry)) {
                throw new CannotRevert("This change cannot be undone by this user, who is no longer allowed to {$entry->data['can']} {$entry->label()}.");
            }
        }

        $this->assertVisible(array_filter($entries, fn (Entry $entry) => $entry->isCreation()));
    }

    /**
     * Rows the user could see through the global scopes of their model (the tenant, usually)
     * have to be visible still. What was edited or deleted is looked at once it is back.
     *
     * @param  array<Entry>  $entries
     */
    public function assertVisible(array $entries): void
    {
        $models = [];

        foreach ($entries as $entry) {
            if ($entry->data['scoped'] ?? false) {
                $models[$entry->data['model']][(string) $entry->data['id']] = $entry;
            }
        }

        foreach ($models as $entries) {
            $visible = array_flip(self::visible(reset($entries)->model, array_map(fn (Entry $entry) => $entry->data['id'], array_values($entries))));

            if ($hidden = array_diff_key($entries, $visible)) {
                throw new CannotRevert('This change cannot be undone by this user, who can no longer see '.reset($hidden)->label().'.');
            }
        }
    }

    public static function isScoped(Model $model): bool
    {
        return array_diff(array_keys($model->getGlobalScopes()), [SoftDeletingScope::class]) !== [];
    }

    /**
     * Which of these keys the application can see now, trash included.
     *
     * @param  list<mixed>  $keys
     * @return list<string>
     */
    public static function visible(Model $model, array $keys): array
    {
        $visible = [];

        foreach (array_chunk($keys, 500) as $chunk) {
            array_push($visible, ...$model->newQuery()
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->whereIn($model->getQualifiedKeyName(), $chunk)
                ->toBase()
                ->useWritePdo()
                ->pluck($model->getQualifiedKeyName())
                ->map(strval(...)));
        }

        return $visible;
    }

    private function allows(string $ability, Entry $entry): bool
    {
        try {
            $target = match (true) {
                $entry->model === null => Snapshot::newModel($entry->data['relation']['model'])->newQueryWithoutScopes()->find($entry->data['relation']['id']),
                $ability === 'create' => $entry->model::class,
                default => $entry->currentModel(),
            };

            return $target !== null && app(Gate::class)->forUser($this->user)->allows($ability, $target);
        } catch (Throwable) {
            // For example, a policy that needs more arguments
            return false;
        }
    }

    /**
     * @return array{string, class-string<Model>}
     */
    private function ability(Entry $entry): array
    {
        if ($entry->model === null) {
            return ['update', Snapshot::newModel($entry->data['relation']['model'])::class];
        }

        $softDeletes = method_exists($entry->model, 'getDeletedAtColumn');

        return [match (true) {
            $entry->isCreation() => 'create',
            $entry->isRemoval() && $softDeletes => 'forceDelete',
            $entry->data['op'] === Change::DELETE => 'delete',
            $softDeletes && isset($entry->data['before'][$entry->model->getDeletedAtColumn()]) => 'restore',
            default => 'update',
        }, $entry->model::class];
    }
}
