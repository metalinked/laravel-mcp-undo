<?php

namespace Metalinked\McpUndo;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Metalinked\McpUndo\Contracts\BlocksRevert;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Exceptions\StillInUse;
use Metalinked\McpUndo\Models\Change;

/**
 * Undoes one logged change: every row goes back to how it was, or none does. It refuses
 * rather than overwrite anything edited afterwards.
 */
class Reverter
{
    use DetectsConcurrencyErrors;

    /** @var list<Entry> */
    public readonly array $entries;

    /** @var array<string, true> Ids of the rows this undo deletes */
    private array $leaving = [];

    /** @var array<string, true> Ids of the other rows of the change */
    private array $staying = [];

    /** @var list<array<string, mixed>> What went with the records that were deleted even if used, as log entries */
    private array $lost = [];

    private References $references;

    /**
     * @param  list<Closure(Change): ?string>  $blockers  The application's own reasons to refuse
     * @param  Closure(Change): bool|null  $visible  Which other changes can be named to the user. Null for all
     */
    public function __construct(
        public readonly Change $change,
        private Capture $capture,
        private ?Access $access = null,
        private array $blockers = [],
        private ?Closure $visible = null,
    ) {
        $this->entries = array_map(fn (array $entry) => new Entry($entry), $change->entries);
    }

    /**
     * @return list<array<string, mixed>> What the undo did, as log entries
     */
    public function revert(): array
    {
        $this->assertAllowed();
        $this->assertNotEdited();

        $this->noteLeaving();
        $pending = $this->undoAll(array_reverse($this->entries));

        // New records that point at each other, or rows that swapped a unique value: let go first
        if ($pending['left']) {
            foreach ($pending['left'] as $entry) {
                $this->unlink($entry);
                $this->freeUnique($entry);
            }

            $pending = $this->undoAll($pending['left']);
        }

        if ($pending['left']) {
            throw $pending['error'];
        }

        $restored = array_filter($this->entries, fn (Entry $entry) => $entry->isRemoval());

        foreach (array_column(array_map(fn (Entry $entry) => [$entry->table->id(), $entry->table], $restored), 1, 0) as $table) {
            $table->catchUpWithIds();
        }

        $this->access?->assertVisible(array_filter($this->entries, fn (Entry $entry) => ! $entry->isCreation()));

        $entries = array_map(fn (array $entry) => [
            ...$entry,
            'op' => match (true) {
                $entry['before'] === null => Change::DELETE,
                $entry['after'] === null => Change::CREATE,
                default => Change::UPDATE,
            },
            'before' => $entry['after'],
            'after' => $entry['before'],
        ], array_reverse(array_map(fn (Entry $entry) => $entry->data, $this->entries)));

        return $this->lost ? Entry::merge($entries, $this->lost) : $entries;
    }

    /**
     * The connections it writes to.
     *
     * @return array<string, Connection>
     */
    public function connections(): array
    {
        $connections = array_map(fn (Entry $entry) => $entry->table->connection, $this->entries);

        return array_combine(array_map(fn (Connection $connection) => (string) $connection->getName(), $connections), $connections);
    }

    /**
     * Undo in this order, coming back later to what the database does not accept yet.
     *
     * @param  list<Entry>  $entries
     * @return array{left: list<Entry>, error: CannotRevert|QueryException|null}
     */
    private function undoAll(array $entries): array
    {
        do {
            $left = [];
            $error = null;

            foreach ($entries as $entry) {
                try {
                    $entry->table->connection->transaction(fn () => $this->undo($entry));
                } catch (QueryException|StillInUse $e) {
                    if ($this->causedByConcurrencyError($e)) {
                        throw $e;
                    }

                    $left[] = $entry;
                    $error ??= $e;
                }
            }

            $progress = count($left) < count($entries);
            $entries = $left;
        } while ($left && $progress);

        return ['left' => $left, 'error' => $error];
    }

    private function undo(Entry $entry): void
    {
        if ($entry->isKeyless()) {
            $entry->table->setCount($entry->data['before'] ?? $entry->data['after'], $entry->data['copies'][0]);

            return;
        }

        $current = $entry->current();
        $isUsed = false;

        if ($entry->isCreation()) {
            // A cascade of this same undo may have taken it already
            if ($current === null || $this->isTrashed($entry, $current)) {
                return;
            }

            $isUsed = $this->isUsed($entry, $current);
        }

        $hasEvents = $entry->model && ! ($entry->data['quiet'] ?? false);
        $write = match (true) {
            ! $entry->model => fn () => $this->undoRow($entry),
            $hasEvents => fn () => $this->undoModel($entry),
            default => fn () => Model::withoutEvents(fn () => $this->undoModel($entry)),
        };

        if (! $hasEvents && ! $isUsed) {
            $write();
            $entry->model && $this->restoreEntry($entry, $current);

            return;
        }

        $tracker = new Tracker;
        $this->capture->track($tracker, $write);
        $lost = $isUsed ? $this->lostWith($tracker, $entry, $current) : null;

        // The application's listeners run, for caches or search indexes, but what they write
        // is taken back: the rows have to end up as they were, not as a new save leaves them
        if ($hasEvents) {
            $this->settle($tracker, $entry, $current, $lost);
        }

        if ($isUsed) {
            array_push($this->lost, ...$tracker->entries($lost));
        }
    }

    /**
     * The rows that used a record and go with it, or let go of it: by a foreign key, or because
     * its model does it in an event. Putting them back would leave them pointing at nothing.
     *
     * @return array<string, true> By id
     */
    private function lostWith(Tracker $tracker, Entry $entry, array $current): array
    {
        $lost = [];
        $key = $entry->table->keyOf($current);

        foreach ($tracker->rows() as $row) {
            if ($row['before'] === null || $row['id'] === $entry->table->idOf($current) || isset($this->leaving[$row['id']])) {
                continue;
            }

            $unlinked = fn () => array_filter($row['before'], fn (mixed $value, string $column) => $value !== null && $row['current'][$column] === null
                && array_filter($key, fn (mixed $id) => Snapshot::same($id, $value)), ARRAY_FILTER_USE_BOTH);

            if ($row['current'] !== null && ! $this->wentToTrash($row) && ! $unlinked()) {
                continue;
            }

            // It has to go back to how it was before this one can go
            if (isset($this->staying[$row['id']])) {
                throw new StillInUse("Change #{$this->change->id} cannot be undone: {$entry->label()} is used by other records of the same change.");
            }

            $lost[$row['id']] = true;
        }

        return $lost;
    }

    /**
     * @param  array{table: Table, model: ?Model, before: array<string, mixed>, current: array<string, mixed>, ...}  $row
     */
    private function wentToTrash(array $row): bool
    {
        foreach ([$row['model'], ...Models::ofTable((string) $row['table']->connection->getName(), $row['table']->name)] as $model) {
            $column = $model && method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;

            if ($column && ($row['before'][$column] ?? null) === null && ($row['current'][$column] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    private function undoRow(Entry $entry): void
    {
        match (true) {
            $entry->isCreation() => $entry->table->delete($entry->data['key']),
            $entry->isRemoval() => $entry->table->insert($entry->data['before']),
            default => $entry->table->update($entry->data['key'], $entry->data['before']),
        };
    }

    private function undoModel(Entry $entry): void
    {
        if ($entry->isRemoval()) {
            $model = Snapshot::newModel($entry->data['model']);
            $model->setIncrementing(false);
            $model->setRawAttributes($entry->table->writable($entry->data['before']));
            $done = $model->save();
        } elseif ($entry->isCreation()) {
            $done = $entry->currentModel()->delete();
        } else {
            $done = $this->restoreColumns($entry->currentModel(), $entry->table->writable($entry->data['before']));
        }

        if ($done === false) {
            throw new CannotRevert("The application refused to write {$entry->label()}.");
        }
    }

    private function restoreColumns(Model $model, array $before): bool
    {
        // Raw values: a JSON column holds the stored string, not the cast array
        $model->setRawAttributes(array_merge($model->getAttributes(), $before));

        $column = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;

        // Undoing a soft delete goes through restore(), so its model events run
        if ($column && array_key_exists($column, $before) && $before[$column] === null && method_exists($model, 'restore')) {
            return (bool) $model->restore();
        }

        return $model->save();
    }

    /**
     * Leave the entry's row as it was before the change, and any other row a listener wrote as
     * it was before the listener ran.
     *
     * @param  array<string, true>|null  $lost  If others used the record, ids of the rows that went with it
     */
    private function settle(Tracker $tracker, Entry $entry, ?array $current, ?array $lost): void
    {
        $target = $entry->table->idOf($current ?? $entry->data['before']);
        $rows = array_reverse($tracker->rows());

        if ($unrecorded = $tracker->unrecorded()) {
            throw new CannotRevert("Change #{$this->change->id} cannot be undone: undoing {$entry->label()} makes the application write to ".implode(', ', array_keys($unrecorded)).' in a way that cannot be taken back.');
        }

        foreach ($rows as $row) {
            if ($row['id'] !== $target && ! isset($this->leaving[$row['id']]) && ! isset($lost[$row['id']])) {
                $this->restoreRow($row['table'], $row['key'], $row['current'], $row['before'], []);
            }
        }

        foreach ($tracker->keylessRows() as $row) {
            // Of a used record, nothing says which of them pointed at it
            if ($row['before'] !== $row['current'] && $lost === null) {
                $row['table']->setCount($row['row'], $row['before']);
            }
        }

        // Last, and whatever the application did or did not do with it
        $this->restoreEntry($entry, $current);
    }

    /**
     * Leave the row of the entry exactly as it was. Saving its model is not enough: Eloquent
     * writes nothing when a cast makes both values equal, such as 5 and 3 for a boolean.
     */
    private function restoreEntry(Entry $entry, ?array $current): void
    {
        if ($entry->isCreation()) {
            return;
        }

        $wanted = $entry->isRemoval() ? $entry->data['before'] : [...$current, ...$entry->data['before']];
        $key = $entry->table->keyOf($current ?? $entry->data['before']);
        $this->restoreRow($entry->table, $key, $entry->table->find($key), $wanted, Snapshot::ignored($entry->model));
    }

    /**
     * @param  list<string>  $ignored
     */
    private function restoreRow(Table $table, array $key, ?array $current, ?array $wanted, array $ignored): void
    {
        if ($wanted === null) {
            $current === null ?: $table->delete($key);
        } elseif ($current === null) {
            $table->insert($wanted);
        } else {
            // Of a float, down to the last digit: the model may have written only the first 14
            $floats = array_filter(array_diff_key($wanted, array_flip($ignored)), fn (mixed $value, string $column) => is_float($value) && $value !== $current[$column], ARRAY_FILTER_USE_BOTH);

            if ($different = $floats + array_flip(Snapshot::differences($wanted, $current, $ignored))) {
                $table->update($key, array_intersect_key($wanted, $different));
            }
        }
    }

    private function unlink(Entry $entry): void
    {
        if ($entry->isCreation() && ! $entry->isKeyless() && $columns = $entry->table->nullableForeignKeys()) {
            if ($current = $entry->current()) {
                $entry->table->update($entry->table->keyOf($current), array_fill_keys($columns, null));
            }
        }
    }

    private function freeUnique(Entry $entry): void
    {
        if ($entry->isKeyless() || $entry->isCreation() || $entry->isRemoval() || ! $current = $entry->current()) {
            return;
        }

        foreach ($entry->table->freeValues(array_keys($entry->data['before'])) as $column => $value) {
            try {
                $entry->table->connection->transaction(fn () => $entry->table->update($entry->table->keyOf($current), [$column => $value]));
            } catch (QueryException $e) {
                if ($this->causedByConcurrencyError($e)) {
                    throw $e;
                }

                // For example, an enum. If it was needed, the undo is refused
            }
        }
    }

    private function noteLeaving(): void
    {
        $keys = [];

        foreach ($this->entries as $entry) {
            if ($entry->isKeyless() || ! $current = $entry->current()) {
                continue;
            }

            if ($entry->isCreation()) {
                $this->leaving[$entry->table->idOf($current)] = true;
                $keys[$entry->table->name][] = $entry->table->keyOf($current);
            } else {
                $this->staying[$entry->table->idOf($current)] = true;
            }
        }

        $this->references = new References($keys);
    }

    public function assertAllowed(): void
    {
        $change = $this->change;

        if ($change->reverted_by_id) {
            throw new CannotRevert("Change #{$change->id} was already undone by #{$change->reverted_by_id}.");
        }

        if ($change->action === Change::REVERT) {
            throw new CannotRevert("Change #{$change->id} is an undo, and undos cannot be undone.");
        }

        if ($change->unrecorded) {
            $tables = implode(', ', array_map(fn (string $table, string $why) => "$table: $why", array_keys($change->unrecorded), $change->unrecorded));

            throw new CannotRevert("Change #{$change->id} cannot be undone: it also made writes that could not be recorded ($tables), so it would be left half undone.");
        }

        foreach (Models::behind($this->entries) as $record) {
            if ($record instanceof BlocksRevert && $reason = $record->revertBlockedReason($change)) {
                throw new CannotRevert("Change #{$change->id} cannot be undone: {$reason}");
            }
        }

        foreach ($this->blockers as $blocker) {
            if ($reason = $blocker($change)) {
                throw new CannotRevert("Change #{$change->id} cannot be undone: {$reason}");
            }
        }

        $this->access?->assertAllowed($this->entries);
    }

    private function assertNotEdited(): void
    {
        ['deleted' => $deleted, 'overwritten' => $overwritten] = $this->conflicts();

        if (! $conflicts = [...$deleted, ...$overwritten]) {
            return;
        }

        $harm = implode(' and ', array_filter([
            $deleted ? 'delete what it created, later edits included' : null,
            $overwritten ? 'overwrite newer work' : null,
        ]));

        $reverter = fn (Change $change) => new self($change, $this->capture, $this->access, $this->blockers, $this->visible);
        $first = array_map(fn (int $id) => "#$id", (new LaterChanges($this, $reverter, $this->visible ?? fn () => true))->toUndoFirst());
        $last = array_pop($first);

        $advice = match (true) {
            $last === null => 'Change it by hand instead.',
            $first === [] => "Undo change {$last} first, if the user wants to lose it too.",
            default => 'Undo changes '.implode(', ', $first)." and {$last} first, in that order, if the user wants to lose them too.",
        };

        throw new CannotRevert("Change #{$this->change->id} was edited afterwards, so undoing it would {$harm} (".implode('; ', $conflicts)."). {$advice}");
    }

    /**
     * What differs from how the change left things, as "Model #id: columns", by what the
     * undo would do with it.
     *
     * @return array{deleted: list<string>, overwritten: list<string>}
     */
    private function conflicts(): array
    {
        $conflicts = $deleted = [];

        foreach ($this->entries as $entry) {
            if ($entry->isKeyless()) {
                if ($entry->table->count($entry->data['before'] ?? $entry->data['after']) !== $entry->data['copies'][1]) {
                    $conflicts[] = $entry->label();
                }
            } elseif (! $current = $entry->current()) {
                if (! $entry->isRemoval() && ! $entry->isNotification()) {
                    $conflicts[] = $entry->label().' no longer exists';
                }
            } elseif ($entry->isRemoval()) {
                $conflicts[] = $entry->label().' exists again';
            } elseif ($changed = Snapshot::differences($entry->data['after'], $current, $entry->ignored())) {
                $label = $entry->label().': '.implode(', ', $changed);
                $entry->isCreation() ? $deleted[] = $label : $conflicts[] = $label;
            }

            if ($this->linkedAgain($entry)) {
                $conflicts[] = $entry->label().' was added again';
            }
        }

        return ['deleted' => array_values(array_unique($deleted)), 'overwritten' => array_values(array_unique($conflicts))];
    }

    /**
     * Rows that link again what this one had unlinked. Many pivot tables have no unique index, so
     * putting it back could link the same two twice.
     *
     * @return list<array<string, mixed>>
     */
    public function linkedAgain(Entry $entry): array
    {
        if (! $entry->isRemoval() || ! isset($entry->data['relation'])) {
            return [];
        }

        $link = array_intersect_key($entry->data['before'], array_flip($entry->data['relation']['columns']));
        $rows = $entry->table->findAny([$link]);

        // Not counting what the change itself left there
        foreach ($this->entries as $other) {
            if ($other->table->id() !== $entry->table->id()) {
                continue;
            }

            if ($other->isKeyless()) {
                $rows = array_filter($rows, fn (array $row) => $row != ($other->data['before'] ?? $other->data['after']));
            } elseif ($other->isCreation()) {
                $rows = array_filter($rows, fn (array $row) => $entry->table->keyOf($row) != $other->data['key']);
            }
        }

        return array_values($rows);
    }

    /**
     * Whether other records use it, when the application says that it can be deleted even then.
     */
    private function isUsed(Entry $entry, array $current): bool
    {
        if (! $tables = $this->references->to($entry, $current)) {
            return false;
        }

        $forced = config('mcp-undo.delete_even_if_used', []);

        if ($forced !== '*' && ! ($entry->model && in_array($entry->model::class, (array) $forced, true))) {
            throw new StillInUse("Change #{$this->change->id} cannot be undone: {$entry->label()} is already used by other records (".implode(', ', $tables).'), which would be lost or left orphaned.');
        }

        return true;
    }

    private function isTrashed(Entry $entry, array $row): bool
    {
        return $entry->model && method_exists($entry->model, 'getDeletedAtColumn') && ($row[$entry->model->getDeletedAtColumn()] ?? null) !== null;
    }
}
