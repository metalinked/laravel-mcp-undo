<?php

namespace Metalinked\McpUndo;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Models\Change;

/**
 * When an undo is refused because of later edits, finds the logged changes that made them.
 * It only names them if undoing them, from last to first, really leaves the way clear.
 */
final class LaterChanges
{
    // Reading them takes time, and this is only for a better message
    private const MOST = 1000;

    /** @var array<string, array<string, true>|true> What has to go back, by row: some columns, or all of it */
    private array $wanted = [];

    /** @var array<string, array<string, mixed>|null> Rows as they are now, and then as each undo would leave them */
    private array $rows = [];

    /**
     * @param  Closure(Change): Reverter  $reverter
     * @param  Closure(Change): bool  $visible
     */
    public function __construct(private Reverter $target, private Closure $reverter, private Closure $visible) {}

    /**
     * Ids in the order to undo them. Empty when they do not explain everything, for example
     * because somebody edited the records outside MCP too.
     *
     * @return list<int>
     */
    public function toUndoFirst(): array
    {
        foreach ($this->target->entries as $entry) {
            $this->wantConflicts($entry);
        }

        $this->wantRelinked($this->target);
        $needed = [];

        // From first to last, because what has to be undone can have later edits of its own
        foreach ($this->later() as $change) {
            try {
                $reverter = ($this->reverter)($change);
            } catch (CannotRevert|DecryptException) {
                // If it matters, the rows will not match below
                continue;
            }

            if (! array_filter($reverter->entries, $this->touches(...))) {
                continue;
            }

            if (! ($this->visible)($change)) {
                return [];
            }

            try {
                $reverter->assertAllowed();
            } catch (CannotRevert) {
                return [];
            }

            foreach ($reverter->entries as $entry) {
                $this->want($entry);
            }

            $this->wantRelinked($reverter);
            $needed[$change->id] = $reverter;
        }

        $needed = array_reverse($needed, true);

        foreach ($needed as $reverter) {
            if (! $this->isClear($reverter)) {
                return [];
            }

            foreach ($reverter->entries as $entry) {
                $before = self::values($entry, 'before');
                $this->rows[self::id($entry)] = $before === null ? null : [...$this->row($entry) ?? [], ...$before];
            }
        }

        return $this->isClear($this->target) ? array_keys($needed) : [];
    }

    /**
     * @return iterable<Change>
     */
    private function later(): iterable
    {
        return Change::query()
            ->where('id', '>', $this->target->change->id)
            ->whereNull('reverted_by_id')
            ->where('action', '!=', Change::REVERT)
            ->lazyById(100)
            ->take(self::MOST);
    }

    private function wantConflicts(Entry $entry): void
    {
        [$after, $row] = [self::values($entry, 'after'), $this->row($entry)];

        if ($after === null || $row === null) {
            if ($after !== $row && ! ($row === null && $entry->isNotification())) {
                $this->wanted[self::id($entry)] = true;
            }
        } elseif ($columns = Snapshot::differences($after, $row, self::ignored($entry))) {
            $this->wanted[self::id($entry)] = array_fill_keys($columns, true);
        }
    }

    private function want(Entry $entry): void
    {
        $wanted = $this->wanted[$id = self::id($entry)] ?? [];
        $whole = $wanted === true || $entry->isCreation() || $entry->isRemoval();

        $this->wanted[$id] = $whole ? true : $wanted + array_fill_keys(self::columns($entry), true);
    }

    private function wantRelinked(Reverter $reverter): void
    {
        foreach ($this->relinked($reverter) as $id) {
            $this->wanted[$id] = true;
        }
    }

    private function touches(Entry $entry): bool
    {
        if (! $wanted = $this->wanted[self::id($entry)] ?? null) {
            return false;
        }

        return $wanted === true || $entry->isCreation() || $entry->isRemoval()
            || array_intersect_key($wanted, array_flip(self::columns($entry)));
    }

    // Whether the undo would find every row as its change left it
    private function isClear(Reverter $reverter): bool
    {
        foreach ($reverter->entries as $entry) {
            [$after, $row] = [self::values($entry, 'after'), $this->row($entry)];

            if ($row === null && $entry->isNotification()) {
                continue;
            }

            if ($after === null || $row === null ? $after !== $row : Snapshot::differences($after, $row, self::ignored($entry))) {
                return false;
            }
        }

        foreach ($this->relinked($reverter) as $id) {
            if ($this->rows[$id] !== null && $this->rows[$id] !== ['copies' => 0]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Rows that link again what the change had unlinked.
     *
     * @return list<string>
     */
    private function relinked(Reverter $reverter): array
    {
        $ids = [];

        foreach ($reverter->entries as $entry) {
            foreach ($reverter->linkedAgain($entry) as $row) {
                $keyless = ! $entry->table->key();
                $ids[] = $id = self::idOf($entry->table, $keyless ? $row : $entry->table->keyOf($row), $keyless);

                if (! array_key_exists($id, $this->rows)) {
                    $this->rows[$id] = $keyless ? ['copies' => $entry->table->count($row)] : $row;
                }
            }
        }

        return $ids;
    }

    private function row(Entry $entry): ?array
    {
        if (! array_key_exists($id = self::id($entry), $this->rows)) {
            $this->rows[$id] = $entry->isKeyless()
                ? ['copies' => $entry->table->count($entry->data['before'] ?? $entry->data['after'])]
                : $entry->current();
        }

        return $this->rows[$id];
    }

    // Of rows that only their values identify, what changes is how many there are
    private static function values(Entry $entry, string $side): ?array
    {
        return $entry->isKeyless() ? ['copies' => $entry->data['copies'][$side === 'before' ? 0 : 1]] : $entry->data[$side];
    }

    /**
     * @return list<string>
     */
    private static function columns(Entry $entry): array
    {
        return array_values(array_diff(array_keys(self::values($entry, 'after') ?? []), self::ignored($entry)));
    }

    /**
     * @return list<string>
     */
    private static function ignored(Entry $entry): array
    {
        return $entry->isKeyless() ? [] : $entry->ignored();
    }

    private static function id(Entry $entry): string
    {
        return $entry->isKeyless()
            ? self::idOf($entry->table, $entry->data['before'] ?? $entry->data['after'], true)
            : self::idOf($entry->table, $entry->model ? [$entry->data['id']] : $entry->data['key'], false);
    }

    private static function idOf(Table $table, array $values, bool $keyless): string
    {
        $values = array_map(fn (mixed $value) => $value === null ? null : (string) $value, $values);
        ksort($values);

        return $table->id().'|'.($keyless ? 'values' : 'key').'|'.serialize($keyless ? $values : array_values($values));
    }
}
