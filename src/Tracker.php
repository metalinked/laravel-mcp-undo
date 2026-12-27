<?php

namespace Metalinked\McpUndo;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Model;
use Metalinked\McpUndo\Models\Change;
use Throwable;

/**
 * Notes every row before it is written for the first time and after it is written for the
 * last. Rollbacks and repeated writes come out right because only the two ends count.
 *
 * The second reading is made while the row is still locked, before the transaction commits. Any
 * later and an edit that somebody else makes in between would look like ours.
 */
final class Tracker
{
    use DetectsConcurrencyErrors;

    /** @var array<string, array<string, mixed>> Rows with a key */
    private array $rows = [];

    /** @var array<string, array{table: Table, row: array, before: int, current: int, relation: ?array, at: int}> Rows that only the whole row identifies */
    private array $keyless = [];

    /** @var array<string, mixed>|null The statement that is running */
    private ?array $running = null;

    /** @var list<array<string, mixed>> Inserts whose new rows have not been read yet */
    private array $inserted = [];

    /** @var array<string, string> Why the writes to a table could not be recorded */
    private array $unrecorded = [];

    /** @var array<string, true> Rows written since they were last read */
    private array $stale = [];

    /** @var array<string, array{array, array}> What was noted before the open transaction, by connection */
    private array $saved = [];

    /** @var array<string, true> Of the rows of the current statement, those seen through the global scopes */
    private array $visible = [];

    private int $clock = 0;

    private bool $full = false;

    public function before(Write $write, string $sql): void
    {
        $this->readInserted();
        $this->running = ['sql' => $sql, 'write' => $write, 'problem' => null, 'insert' => null];

        try {
            $this->running['problem'] = $this->full ? $this->tooManyInTotal() : $this->reading($write->connection, fn () => match ($write->verb) {
                'insert', 'upsert' => $this->beforeInsert($write),
                'update' => $this->beforeUpdate($write),
                'delete' => $write->truncates ? $this->beforeTruncate($write, $sql) : $this->beforeDelete($write),
                default => 'the statement is not one this package can read',
            });
        } catch (Throwable $e) {
            $this->survive($e, $write->connection);
            $this->running['problem'] = 'the rows could not be read';
        }
    }

    /**
     * The statement ran. Nothing can be queried here: on MySQL it would reset the last
     * insert id before the application reads it.
     */
    public function after(string $sql, Connection $connection): void
    {
        $running = $this->running;
        $this->running = null;

        if ($running === null || $running['sql'] !== $sql) {
            $table = Sql::table($sql, $connection) ?? 'an unknown table';

            if (! Snapshot::isIgnoredTable($table)) {
                $this->unrecorded[$table] = 'the connection was not being watched';
            }

            return;
        }

        $write = $running['write'];

        if ($running['problem'] !== null) {
            $this->unrecorded[$write->table ?? 'an unknown table'] = $running['problem'];
        }

        foreach ($running['write']->otherTables as $table) {
            $this->unrecorded[$table] = 'it was written through a join';
        }

        if ($insert = $running['insert']) {
            try {
                $this->inserted[] = [...$insert, 'last_id' => $insert['generated'] ? $this->reading($connection, $insert['table']->lastId(...)) : null];
            } catch (Throwable $e) {
                $this->survive($e, $connection);
                $this->unrecorded[$write->table] = 'the new rows could not be read';
            }
        } elseif ($connection->transactionLevel() === 0) {
            $this->read();
        }
    }

    /**
     * Read the rows as the last statements left them.
     */
    public function read(): void
    {
        $this->readInserted();

        [$stale, $this->stale] = [$this->stale, []];
        $tables = [];

        foreach (array_intersect_key($this->rows, $stale) as $id => $row) {
            $tables[$row['table']->id()][$id] = $row;
        }

        foreach ($tables as $rows) {
            $table = reset($rows)['table'];

            try {
                $found = array_column(array_map(fn (array $row) => [$table->idOf($row), $row], $this->reading($table->connection, fn () => $table->findAny(array_column($rows, 'key')))), 1, 0);
            } catch (Throwable $e) {
                $this->survive($e, $table->connection);
                $this->unrecorded[$table->name] = 'the rows could not be read';

                continue;
            }

            foreach ($rows as $id => $row) {
                $this->rows[$id]['current'] = $found[$id] ?? null;
            }
        }

        foreach (array_intersect_key($this->keyless, $stale) as $id => $row) {
            try {
                $this->keyless[$id]['current'] = $this->reading($row['table']->connection, fn () => $row['table']->count($row['row']));
            } catch (Throwable $e) {
                $this->survive($e, $row['table']->connection);
                $this->unrecorded[$row['table']->name] = 'the rows could not be read';
            }
        }
    }

    /**
     * Remember what was noted before a transaction. If it is rolled back and tried again, its
     * rows may have changed in between, so they have to be read as if for the first time.
     */
    public function began(Connection $connection): void
    {
        if ($connection->transactionLevel() === 1) {
            $this->read();
            $this->saved[$connection->getName()] = [$this->rows, $this->keyless];
        }
    }

    public function rolledBack(Connection $connection): void
    {
        $saved = $this->saved[$connection->getName()] ?? null;

        // Back to a savepoint: the rows are still locked, so they only have to be read again
        if ($connection->transactionLevel() > 0 || $saved === null) {
            $this->stale = array_fill_keys([...array_keys($this->rows), ...array_keys($this->keyless)], true);
            $this->inserted = array_map(fn (array $insert) => [...$insert, 'undone' => true], $this->inserted);
            $this->read();

            return;
        }

        $elsewhere = fn (array $row) => $row['table']->connection !== $connection;
        $this->rows = array_filter($this->rows, $elsewhere) + $saved[0];
        $this->keyless = array_filter($this->keyless, $elsewhere) + $saved[1];
        $this->inserted = array_values(array_filter($this->inserted, $elsewhere));
        $this->stale = array_intersect_key($this->stale, $this->rows + $this->keyless);
    }

    /**
     * Something of the package itself failed before or after this statement.
     */
    public function failed(Throwable $e, string $sql, Connection $connection): void
    {
        $this->survive($e, $connection);
        $this->unrecorded[Sql::table($sql, $connection) ?? 'an unknown table'] = 'the statement could not be read';
    }

    /**
     * PostgreSQL gives up the whole transaction when a query in it fails. If it is one of
     * ours, the application has to be able to go on.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function reading(Connection $connection, Closure $read): mixed
    {
        if ($connection->getDriverName() !== 'pgsql' || ! $connection->getPdo()->inTransaction()) {
            return $read();
        }

        $pdo = $connection->getPdo();
        $pdo->exec('savepoint mcp_undo');

        try {
            $result = $read();
        } catch (Throwable $e) {
            $pdo->exec('rollback to savepoint mcp_undo');

            throw $e;
        }

        $pdo->exec('release savepoint mcp_undo');

        return $result;
    }

    /**
     * Recording must never break the write it is watching. But the database undoes the whole
     * transaction on a deadlock, and the application has to know: going on would save only
     * what comes after.
     */
    private function survive(Throwable $e, Connection $connection): void
    {
        if ($connection->transactionLevel() > 0 && $this->causedByConcurrencyError($e)) {
            throw $e;
        }

        report($e);
    }

    /**
     * @return array<string, string>
     */
    public function unrecorded(): array
    {
        return $this->unrecorded;
    }

    /**
     * The rows written, with how they were and how they are now, in the order they were written.
     *
     * @return list<array{table: Table, id: string, key: array, before: ?array, current: ?array, columns: array<string, true>|null, model: ?Model, events: bool, relation: ?array, at: int}>
     */
    public function rows(): array
    {
        $this->read();
        $rows = array_values($this->rows);
        usort($rows, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return $rows;
    }

    /**
     * @return list<array{table: Table, row: array, before: int, current: int, relation: ?array, at: int}>
     */
    public function keylessRows(): array
    {
        $this->read();

        return array_values($this->keyless);
    }

    /**
     * What is different now, as log entries.
     *
     * @param  array<string, mixed>|null  $only  Of the rows with a key, only those with these ids
     * @return list<array<string, mixed>>
     */
    public function entries(?array $only = null): array
    {
        $entries = [];

        foreach ($this->rows() as $row) {
            if (($only === null || isset($only[$row['id']])) && $entry = $this->entry($row)) {
                $entries[$row['at']] = $entry;
            }
        }

        foreach ($this->keylessRows() as $row) {
            if ($row['before'] === $row['current']) {
                continue;
            }

            $created = $row['current'] > $row['before'];

            $entries[$row['at']] = array_filter([
                'op' => $created ? Change::CREATE : Change::DELETE,
                'table' => $row['table']->name,
                'connection' => $row['table']->connection->getName(),
                'relation' => $row['relation'],
            ]) + [
                'key' => null,
                'copies' => [$row['before'], $row['current']],
                'before' => $created ? null : $row['row'],
                'after' => $created ? $row['row'] : null,
            ];
        }

        ksort($entries);

        return array_values($entries);
    }

    private function entry(array $row): ?array
    {
        ['table' => $table, 'model' => $model, 'before' => $before, 'current' => $current] = $row;

        if ($before === null && $current === null) {
            return null;
        }

        $entry = $model
            ? array_filter(['model' => Snapshot::typeOf($model), 'id' => ($current ?? $before)[$model->getKeyName()], 'quiet' => ! $row['events'], 'scoped' => $row['scoped']])
            : array_filter(['table' => $table->name, 'connection' => $table->connection->getName(), 'key' => $row['key'], 'relation' => $row['relation']]);

        if ($before === null) {
            return ['op' => Change::CREATE, ...$entry, 'before' => null, 'after' => $current];
        }

        if ($current === null) {
            return ['op' => Change::DELETE, ...$entry, 'before' => $before, 'after' => null];
        }

        // Only the columns that were written: someone else may have edited the others meanwhile
        $written = $row['columns'] === null ? $before : array_intersect_key($before, $row['columns']);
        $changed = array_flip(Snapshot::differences($written, $current, Snapshot::ignored($model)));

        if (! $changed) {
            return null;
        }

        $deletedAt = $model && method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;

        return [
            'op' => $deletedAt && isset($changed[$deletedAt]) && $before[$deletedAt] === null ? Change::DELETE : Change::UPDATE,
            ...$entry,
            'before' => array_intersect_key($before, $changed),
            'after' => array_intersect_key($current, $changed),
        ];
    }

    private function beforeUpdate(Write $write): ?string
    {
        // Timestamps and ignored columns are not changes
        if (! array_diff($write->columns, Snapshot::ignored($write->model))) {
            return null;
        }

        $table = Table::of($write->connection, $write->table);
        $write->columns = array_keys($table->named(array_flip($write->columns)));

        if (array_filter($write->columns, fn (string $column) => ! $table->hasColumn($column))) {
            return 'it has a column that the table does not show';
        }

        if ($table->key() && array_intersect($write->columns, $table->key())) {
            return 'it changed the key of the rows';
        }

        if (($rows = $this->matching($write, $table)) === null) {
            return $this->tooMany();
        }

        if (! $this->follow($table, $rows, 'on_update', $write->columns)) {
            return $this->tooMany();
        }

        foreach ($rows as $row) {
            if ($table->key()) {
                $this->note($table, $row, $write->columns, $write);
            } else {
                // The new values may be an expression: look for whatever is left of the row
                $this->notePicture($table, $table->comparable(array_diff_key($row, array_flip($write->columns))), $write);
            }
        }

        return null;
    }

    private function beforeDelete(Write $write): ?string
    {
        $table = Table::of($write->connection, $write->table);

        if (($rows = $this->matching($write, $table)) === null || ! $this->follow($table, $rows, 'on_delete')) {
            return $this->tooMany();
        }

        foreach ($rows as $row) {
            $this->noteDeleted($table, $row, $write);
        }

        return null;
    }

    /**
     * PostgreSQL also empties the tables that point at this one, whatever their rows hold.
     */
    private function beforeTruncate(Write $write, string $sql): ?string
    {
        $tables = [$write->table => Table::of($write->connection, $write->table)];

        for ($pending = $tables; preg_match('/\bcascade\b/i', $sql) && $table = array_shift($pending);) {
            foreach ($table->referencedBy() as $foreign) {
                if (! isset($tables[$foreign['table']])) {
                    $pending[] = $tables[$foreign['table']] = Table::of($write->connection, $foreign['table']);
                }
            }
        }

        // Backwards, so the undo starts with the rows that the others need
        foreach (array_reverse($tables) as $table) {
            if (Snapshot::isIgnoredTable($table->name)) {
                continue;
            }

            $rows = $table->rows($table->query()->lockForUpdate()->limit($this->limit() + 1));

            if (count($rows) > $this->limit()) {
                return $this->tooMany();
            }

            $own = $table->name === $write->table ? $write : null;
            $own && $this->noteVisible($own, $table, $rows);

            foreach ($rows as $row) {
                $this->noteDeleted($table, $row, $own);
            }
        }

        return null;
    }

    private function beforeInsert(Write $write): ?string
    {
        if (count($write->rows) > $this->limit()) {
            return $this->tooMany();
        }

        $table = Table::of($write->connection, $write->table);
        $insert = ['table' => $table, 'write' => $write, 'identities' => [], 'generated' => 0, 'alike' => [], 'known' => []];

        $write->columns = array_keys($table->named(array_flip($write->columns)));
        $write->rows = array_map($table->named(...), $write->rows);

        foreach ($write->rows as $values) {
            if (! $table->key()) {
                $this->notePicture($table, $table->comparable($values), $write);

                continue;
            }

            $identities = $table->identities($values);
            $key = array_flip($table->key());
            $complete = array_filter($identities, fn (array $identity) => ! array_diff_key($key, $identity));

            if ($write->verb === 'insert' && $complete) {
                $insert['identities'][] = reset($complete);
            } elseif ($write->verb === 'insert' && $table->autoIncrement() !== null && ($values[$table->autoIncrement()] ?? null) === null) {
                $insert['generated']++;
            } elseif ($identities) {
                array_push($insert['identities'], ...($write->verb === 'insert' ? [reset($identities)] : $identities));
            } elseif ($table->autoIncrement() !== null) {
                $insert['generated']++;
            } elseif ($write->verb === 'insert' && $table->comparable($values)) {
                $insert['alike'][] = $table->comparable($values);
            } else {
                return 'the database generated the keys';
            }
        }

        if ($insert['generated'] && $insert['generated'] !== count($write->rows)) {
            return 'only some of the rows had a key';
        }

        // The database makes the keys and nobody says which: the new rows are those that have these
        // values afterwards and did not exist before
        if ($insert['alike']) {
            $rows = $table->findAny($insert['alike'], $this->limit() + 1);

            if (count($rows) > $this->limit()) {
                return 'the database generated the keys';
            }

            $insert['known'] = array_fill_keys(array_map($table->idOf(...), $rows), true);
        }

        // An upsert or an "insert or ignore" finds some of the rows already there
        if ($write->verb === 'upsert' && $insert['identities']) {
            $rows = $table->findAny($insert['identities']);
            $this->noteVisible($write, $table, $rows);

            foreach ($rows as $row) {
                $this->note($table, $row, array_values(array_diff($write->columns, $table->key())), $write);
            }
        }

        $this->running['insert'] = $insert;

        return null;
    }

    /**
     * Read the rows that earlier statements inserted.
     */
    private function readInserted(): void
    {
        $inserted = $this->inserted;
        $this->inserted = [];

        foreach ($inserted as $insert) {
            ['table' => $table, 'write' => $write] = $insert;

            try {
                $rows = $this->reading($table->connection, function () use ($insert, $table, $write) {
                    foreach ($insert['pictures'] ?? [] as $criteria) {
                        $this->notePicture($table, $criteria, $write, created: true);
                    }

                    $identities = $insert['generated'] ? $this->generatedKeys($insert) : [...$insert['identities'], ...$insert['alike'] ?? []];
                    $rows = [];

                    foreach ($identities ? $table->findAny($identities) : [] as $row) {
                        if (! isset($insert['known'][$id = $table->idOf($row)])) {
                            $rows[$id] = $row;
                        }
                    }

                    // None at all means they were rolled back
                    return $insert['generated'] && $rows && ! $this->areTheInserted($rows, $insert, $identities) ? null : $rows;
                });

                if ($rows === null) {
                    $this->unrecorded[$table->name] = 'the new rows could not be told apart';

                    continue;
                }
            } catch (Throwable $e) {
                $this->survive($e, $table->connection);
                $this->unrecorded[$table->name] = 'the new rows could not be read';

                continue;
            }

            // For example, a key that the database stores in another way
            if ($write?->verb === 'insert' && count($rows) < count($insert['identities']) && ! isset($insert['undone'])) {
                $this->unrecorded[$table->name] = 'the new rows could not be found';
            }

            // For example, somebody else added the same at that moment
            if (($insert['alike'] ?? []) && count($rows) !== count($insert['alike']) + count($insert['identities']) && ! ($rows === [] && isset($insert['undone']))) {
                $this->unrecorded[$table->name] = 'the new rows could not be told apart';

                continue;
            }

            foreach ($rows as $row) {
                $id = $table->idOf($row);

                if (! isset($this->rows[$id])) {
                    $this->note($table, $row, null, $write, created: true);
                }

                $this->stale[$id] = true;
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function generatedKeys(array $insert): array
    {
        ['table' => $table, 'generated' => $count, 'last_id' => $id] = $insert;
        $driver = $table->connection->getDriverName();

        // MySQL answers with the first id of the statement, the others with the last one
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $step = $count > 1 ? (int) $table->connection->selectOne('select @@auto_increment_increment as step', [], false)->step : 1;
            $ids = array_map(fn (int $i) => $id + $i * $step, range(0, $count - 1));
        } else {
            $ids = range($id - $count + 1, $id);
        }

        return array_map(fn (int $id) => [$table->autoIncrement() => $id], $ids);
    }

    /**
     * @param  list<array<string, mixed>>  $keys
     */
    private function areTheInserted(array $rows, array $insert, array $keys): bool
    {
        if (count($rows) !== $insert['generated']) {
            return false;
        }

        // On PostgreSQL another session can take ids in the middle of a statement
        if ($insert['generated'] === 1 || $insert['table']->connection->getDriverName() !== 'pgsql') {
            return true;
        }

        // The database compares: it knows that 10 is 10.00 in a decimal, or a date in a timestamp
        $expected = array_map(fn (array $values, array $key) => [...$insert['table']->comparable(array_filter($values, fn (mixed $value) => $value !== null)), ...$key], $insert['write']->rows, $keys);

        return count($insert['table']->findAny($expected)) === count($rows);
    }

    /**
     * @return list<array<string, mixed>>|null Null when there are too many
     */
    private function matching(Write $write, Table $table): ?array
    {
        $rows = ($write->matching)($this->limit() + 1);

        if (count($rows) > $this->limit()) {
            return null;
        }

        $rows = array_map($table->clean(...), $rows);
        $table->assertFindable($rows);
        $this->noteVisible($write, $table, $rows);

        return $rows;
    }

    /**
     * Which of the rows the application sees through the global scopes of their model. Once
     * they are written it may be too late to know.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function noteVisible(Write $write, Table $table, array $rows): void
    {
        $this->visible = [];

        if (! $write->model || ! $table->key() || ! Access::isScoped($write->model)) {
            return;
        }

        $key = $write->model->getKeyName();
        $visible = array_flip(Access::visible($write->model, array_column($rows, $key)));

        foreach ($rows as $row) {
            if (isset($visible[(string) $row[$key]])) {
                $this->visible[$table->idOf($row)] = true;
            }
        }
    }

    /**
     * Rows of other tables that the database will write on its own through foreign keys.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>|null  $columns
     */
    private function follow(Table $table, array $rows, string $rule, ?array $columns = null, array $seen = []): bool
    {
        if (! $rows) {
            return true;
        }

        foreach ($table->key() ? $rows : [] as $row) {
            $seen[$table->idOf($row)] = true;
        }

        foreach ($table->referencedBy() as $foreign) {
            if (! in_array($foreign[$rule], ['cascade', 'set null', 'set default'], true)
                || ($columns !== null && ! array_intersect($columns, $foreign['foreign_columns']))
                || Snapshot::isIgnoredTable($foreign['table'])) {
                continue;
            }

            $child = Table::of($table->connection, $foreign['table']);
            $criteria = [];

            foreach ($rows as $row) {
                $values = array_map(fn (string $column) => $row[$column] ?? null, $foreign['foreign_columns']);

                if (! in_array(null, $values, true)) {
                    $criteria[] = array_combine($foreign['columns'], $values);
                }
            }

            $children = $criteria ? $child->findAny($criteria, $this->limit() + 1) : [];

            if (count($children) > $this->limit()) {
                return false;
            }

            if ($child->key()) {
                $children = array_values(array_filter($children, fn (array $row) => ! isset($seen[$child->idOf($row)])));
            }

            if ($foreign[$rule] !== 'cascade' || $rule === 'on_update') {
                foreach ($children as $row) {
                    $child->key()
                        ? $this->note($child, $row, $foreign['columns'])
                        : $this->notePicture($child, $child->comparable(array_diff_key($row, array_flip($foreign['columns']))), null);
                }

                continue;
            }

            if (! $this->follow($child, $children, $rule, null, $seen)) {
                return false;
            }

            foreach ($children as $row) {
                $this->noteDeleted($child, $row);
            }
        }

        return true;
    }

    private function noteDeleted(Table $table, array $row, ?Write $write = null): void
    {
        $table->key()
            ? $this->note($table, $row, null, $write)
            : $this->notePicture($table, $table->comparable($row), $write);
    }

    /**
     * @param  list<string>|null  $columns  The columns written, or null for all of them
     */
    private function note(Table $table, array $row, ?array $columns, ?Write $write = null, bool $created = false): void
    {
        $id = $table->idOf($row);

        if (! isset($this->rows[$id]) && $this->isFull($table)) {
            return;
        }

        // Somebody else edited it since our last write: that is what an undo has to go back to
        if (isset($this->rows[$id]['before'], $this->rows[$id]['current']) && ! isset($this->stale[$id])) {
            foreach (Snapshot::differences($row, $this->rows[$id]['current']) as $column) {
                $this->rows[$id]['before'][$column] = $row[$column];
            }
        }

        $this->rows[$id] ??= [
            'table' => $table,
            'id' => $id,
            'key' => $table->keyOf($row),
            'before' => $created ? null : $row,
            'current' => $row,
            'columns' => [],
            'model' => null,
            'events' => false,
            'scoped' => isset($this->visible[$id]),
            'relation' => null,
            'at' => $this->clock++,
        ];

        $this->stale[$id] = true;
        $noted = &$this->rows[$id];

        // Undoing goes backwards, so an edit counts from its last write and a creation from the first
        if ($noted['before'] !== null) {
            $noted['at'] = $this->clock++;
        }

        $noted['columns'] = $columns === null || $noted['columns'] === null ? null : $noted['columns'] + array_fill_keys($columns, true);
        $noted['model'] ??= $write?->model;
        $noted['events'] = $noted['events'] || ($write?->model && $write->events);
        $noted['relation'] ??= $this->relation($write);
    }

    /**
     * Note every row that has these values, for a table where nothing identifies a row.
     *
     * @return array<string, mixed> The same values, to look at them again afterwards
     */
    private function notePicture(Table $table, array $values, ?Write $write, bool $created = false): array
    {
        $copies = [];

        foreach ($table->findAny([$values]) as $row) {
            $id = $table->id().'|'.serialize($row);
            $copies[$id] = ['row' => $row, 'count' => ($copies[$id]['count'] ?? 0) + 1];
        }

        foreach ($copies as $id => ['row' => $row, 'count' => $count]) {
            if (! isset($this->keyless[$id]) && $this->isFull($table)) {
                return $values;
            }

            $this->keyless[$id] ??= [
                'table' => $table,
                'row' => $row,
                'before' => $created ? 0 : $count,
                'current' => $count,
                'relation' => $this->relation($write),
                'at' => $this->clock++,
            ];
            $this->stale[$id] = true;
        }

        // Whatever these rows become is new
        if (! $created) {
            $this->inserted[] = ['table' => $table, 'write' => $write, 'identities' => [], 'generated' => 0, 'pictures' => [$values]];
        }

        return $values;
    }

    /**
     * The many-to-many relation a pivot row was written through.
     *
     * @return array<string, mixed>|null
     */
    private function relation(?Write $write): ?array
    {
        if (! $relation = $write?->relation) {
            return null;
        }

        return [
            'model' => Snapshot::typeOf($relation->getParent()),
            'id' => $relation->getParent()->getKey(),
            'name' => $relation->getRelationName(),
            'columns' => array_values(array_filter([
                $relation->getForeignPivotKeyName(),
                $relation->getRelatedPivotKeyName(),
                method_exists($relation, 'getMorphType') ? $relation->getMorphType() : null,
            ])),
        ];
    }

    // Everything noted is held in memory, and running out of it would stop the tool halfway
    private function isFull(Table $table): bool
    {
        if (! $this->full && count($this->rows) + count($this->keyless) >= (int) config('mcp-undo.max_rows_per_call', 10000)) {
            $this->full = true;
            $this->rows = $this->keyless = $this->inserted = $this->stale = $this->saved = [];
            $this->unrecorded[$table->name] = $this->tooManyInTotal();
        }

        return $this->full;
    }

    private function tooManyInTotal(): string
    {
        return 'the call wrote more than '.config('mcp-undo.max_rows_per_call', 10000).' rows';
    }

    private function limit(): int
    {
        return (int) config('mcp-undo.max_rows', 1000);
    }

    private function tooMany(): string
    {
        return "it wrote more than {$this->limit()} rows at once";
    }
}
