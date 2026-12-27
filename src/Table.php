<?php

namespace Metalinked\McpUndo;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use WeakMap;

/**
 * A database table: what identifies its rows, what points at them, and raw reads and writes.
 */
final class Table
{
    /**
     * What is known of each table. It must not hold the connection: before PHP 8.3 a WeakMap
     * never lets go of a key that its own value points at, and the connection would stay open.
     *
     * @var WeakMap<Connection, array<string, stdClass>>|null
     */
    private static ?WeakMap $known = null;

    /** @var WeakMap<Connection, array<string, list<array<string, mixed>>>>|null Foreign keys by the table they point at */
    private static ?WeakMap $references = null;

    /** @var stdClass&object{columns: array<string, array<string, mixed>>|null, indexes: list<array<string, mixed>>|null} */
    private readonly stdClass $schema;

    private function __construct(public readonly Connection $connection, public readonly string $name)
    {
        self::$known ??= new WeakMap;
        $tables = self::$known[$connection] ?? [];
        $tables[$name] ??= (object) ['columns' => null, 'indexes' => null];
        self::$known[$connection] = $tables;

        $this->schema = $tables[$name];
    }

    public static function of(Connection $connection, string $name): self
    {
        return new self($connection, $name);
    }

    /**
     * The columns that identify a row: the primary key, or a unique index without nulls.
     * Empty when only the whole row does.
     *
     * @return list<string>
     */
    public function key(): array
    {
        $columns = $this->columns();
        $candidates = array_filter($this->indexes(), fn (array $index) => $index['primary'] || ($index['unique']
            && ! array_filter($index['columns'], fn (string $column) => $columns[$column]['nullable'] ?? true)));

        usort($candidates, fn (array $a, array $b) => [$b['primary'], count($a['columns'])] <=> [$a['primary'], count($b['columns'])]);

        return $candidates[0]['columns'] ?? [];
    }

    public function autoIncrement(): ?string
    {
        foreach ($this->columns() as $name => $column) {
            if ($column['auto_increment']) {
                return $name;
            }
        }

        return null;
    }

    /**
     * What finds the row these values belong to: every unique index they fill in.
     *
     * @param  array<string, mixed>  $values
     * @return list<array<string, mixed>>
     */
    public function identities(array $values): array
    {
        $values = array_filter(array_map(Stream::contents(...), $this->named($values)), fn (mixed $value) => $value !== null && ! is_resource($value) && ! $value instanceof Expression);
        $found = [];

        foreach ($this->indexes() as $index) {
            if (($index['unique'] || $index['primary']) && ! array_diff($index['columns'], array_keys($values))) {
                $found[] = array_intersect_key($values, array_flip($index['columns']));
            }
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function keyOf(array $row): array
    {
        return array_replace(array_flip($this->key()), array_intersect_key($row, array_flip($this->key())));
    }

    public function id(): string
    {
        return $this->connection->getName().'|'.$this->name;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function idOf(array $row): string
    {
        return $this->id().'|'.implode("\0", array_map(strval(...), $this->keyOf($row)));
    }

    /**
     * Foreign keys of other tables (or this one) that point at this table.
     *
     * @return list<array<string, mixed>>
     */
    public function referencedBy(): array
    {
        self::$references ??= new WeakMap;
        self::$references[$this->connection] ??= $this->readForeignKeys();

        return self::$references[$this->connection][$this->connection->getTablePrefix().$this->baseName()] ?? [];
    }

    /**
     * This table's own foreign key columns that can be null.
     *
     * @return list<string>
     */
    public function nullableForeignKeys(): array
    {
        $columns = array_merge([], ...array_column($this->connection->getSchemaBuilder()->getForeignKeys($this->name), 'columns'));

        return array_values(array_filter($columns, fn (string $column) => $this->columns()[$column]['nullable'] ?? false));
    }

    public function query(): Builder
    {
        return $this->connection->table($this->name)->useWritePdo();
    }

    /**
     * Values that no other row has, for those of these columns that a unique index limits. Two
     * rows that swapped theirs can only go back if one of them lets go first.
     *
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    public function freeValues(array $columns): array
    {
        $values = [];

        foreach (array_filter($this->indexes(), fn (array $index) => $index['limits'] && ! $index['primary']) as $index) {
            foreach (array_intersect($index['columns'], $columns) as $column) {
                if ($value = $this->freeValue($column)) {
                    $values[$column] = $value[0];

                    break;
                }
            }
        }

        return $values;
    }

    /**
     * @return array{mixed}|array{} Empty when there is no way to know one
     */
    private function freeValue(string $name): array
    {
        $column = $this->columns()[$name];
        $length = preg_match('/\((\d+)\)/', $column['type'], $match) ? (int) $match[1] : 16;

        return match (true) {
            $column['nullable'] => [null],
            preg_match('/^((tiny|small|medium|big)?int|numeric|decimal|float|double|real)/i', $column['type_name']) === 1 => [$this->query()->max($name) + 1],
            preg_match('/char|text/i', $column['type_name']) === 1 => [Str::random(min($length, 16))],
            preg_match('/^(uuid|uniqueidentifier)/i', $column['type_name']) === 1 => [(string) Str::uuid()],
            preg_match('/^(date|timestamp)/i', $column['type_name']) === 1 => [date('Y-m-d', random_int(86400, 2_000_000_000))],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $criteria
     * @return array<string, mixed>|null
     */
    public function find(array $criteria): ?array
    {
        return $this->findAny([$criteria])[0] ?? null;
    }

    /**
     * The rows that match any of the criteria.
     *
     * @param  list<array<string, mixed>>  $criteria
     * @return list<array<string, mixed>>
     */
    public function findAny(array $criteria, ?int $limit = null): array
    {
        $rows = [];
        $column = count($criteria[0] ?? []) === 1 ? array_key_first($criteria[0]) : null;
        $simple = $column !== null && ! array_filter($criteria, fn (array $c) => array_keys($c) !== [$column] || $c[$column] === null);

        foreach (array_chunk($criteria, $simple ? 500 : 50) as $chunk) {
            $query = $this->query()->lockForUpdate();

            $simple
                ? $query->whereIn($column, array_map(fn (array $values) => $this->writable($values)[$column], $chunk))
                : $query->where(function (Builder $query) use ($chunk) {
                    foreach ($chunk as $values) {
                        $query->orWhere(fn (Builder $query) => $this->match($query, $values));
                    }
                });

            array_push($rows, ...$this->rows($limit === null ? $query : $query->limit($limit)));
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(Builder $query): array
    {
        return array_map($this->clean(...), $query->get()->all());
    }

    /**
     * How a row is kept: as the database holds it, without the columns it computes by itself.
     *
     * @return array<string, mixed>
     */
    public function clean(object|array $row): array
    {
        $row = array_filter((array) $row, fn (string $column) => empty($this->columns()[$column]['generation']), ARRAY_FILTER_USE_KEY);

        // A column that "select *" leaves out (invisible, on MySQL) would be lost in silence
        if ($this->missing($row)) {
            $this->schema->columns = null;

            if ($missing = $this->missing($row)) {
                throw new RuntimeException("The table {$this->name} has columns that cannot be seen: ".implode(', ', $missing).'.');
            }
        }

        // PostgreSQL returns binary columns as streams
        return array_map(Stream::contents(...), $row);
    }

    /**
     * The values as the driver wants them: PostgreSQL cuts or refuses binary data sent as text.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function writable(array $values): array
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            return $values;
        }

        foreach ($values as $column => $value) {
            if (is_string($value) && ($this->columns()[$column]['type_name'] ?? null) === 'bytea') {
                $values[$column] = Stream::of($value);
            }
        }

        return $values;
    }

    /**
     * The same with every digit of the numbers: PDO sends a float as text, and PHP writes only
     * 14 of its 17.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function exact(array $values): array
    {
        return array_map(fn (mixed $value) => is_float($value) && is_finite($value) ? var_export($value, true) : $value, $this->writable($values));
    }

    /**
     * The same values by the name the table gives to each column. MySQL and SQLite do not
     * mind the case, so an application can write "Title" in a column called "title".
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function named(array $values): array
    {
        $names = array_combine(array_map(strtolower(...), array_keys($this->columns())), array_keys($this->columns()));
        $named = [];

        foreach ($values as $column => $value) {
            $named[isset($this->columns()[$column]) ? $column : $names[strtolower($column)] ?? $column] = $value;
        }

        return $named;
    }

    /**
     * Emptying a table on PostgreSQL can restart its ids, and putting the rows back does not
     * move them forward again: the next insert would repeat an id.
     */
    public function catchUpWithIds(): void
    {
        if ($this->connection->getDriverName() !== 'pgsql' || ! ($column = $this->autoIncrement()) || ! $sequence = $this->sequence($column)) {
            return;
        }

        $grammar = $this->connection->getQueryGrammar();

        $this->connection->select(
            "select setval(?::regclass, top) from (select max({$grammar->wrap($column)}) as top from {$grammar->wrapTable($this->name)}) as ids where top >= (select last_value from {$sequence})",
            [$sequence],
            false,
        );
    }

    /**
     * The last id that this session generated for the table.
     */
    public function lastId(): mixed
    {
        // The last id of a PostgreSQL session can be of another table, if a trigger writes to it
        if ($this->connection->getDriverName() === 'pgsql' && $sequence = $this->sequence((string) $this->autoIncrement())) {
            return $this->connection->selectOne('select currval(?::regclass) as id', [$sequence], false)->id;
        }

        return $this->connection->getPdo()->lastInsertId();
    }

    /**
     * @phpstan-impure
     *
     * @return list<string>
     */
    private function missing(array $row): array
    {
        return array_keys(array_diff_key(array_filter($this->columns(), fn (array $column) => empty($column['generation'])), $row));
    }

    private function sequence(string $column): ?string
    {
        return $this->connection->selectOne(
            'select pg_get_serial_sequence(?, ?) as name',
            [$this->connection->getQueryGrammar()->wrapTable($this->name), $column],
            false,
        )->name;
    }

    /**
     * The values of a row that can be compared in SQL. JSON, floats, binary data and shapes
     * cannot, or not in every database.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function comparable(array $row): array
    {
        return array_filter($this->named($row), fn (mixed $value, string $column) => ! $value instanceof Expression
            && isset($this->columns()[$column])
            && ! preg_match('/json|xml|float|double|real|blob|binary|bytea|geo|point|polygon|path|box|circle|line|lseg/i', $this->columns()[$column]['type_name']), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * How many rows are exactly like this one. For tables where nothing identifies a row.
     */
    public function count(array $row): int
    {
        return count(array_filter($this->findAny([$this->comparable($row)]), fn (array $found) => $found == $row));
    }

    /**
     * SQLite tells a blob from a text with the same bytes, and PHP cannot. A row with a blob
     * for a key would not be found again.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function assertFindable(array $rows): void
    {
        $blobs = array_filter($this->key(), fn (string $column) => preg_match('/blob|binary/i', $this->columns()[$column]['type_name']));

        if ($rows && $blobs && $this->connection->getDriverName() === 'sqlite' && count($this->findAny(array_map($this->keyOf(...), $rows))) < count($rows)) {
            throw new RuntimeException("The keys of {$this->name} are blobs.");
        }
    }

    public function insert(array $row): void
    {
        $this->query()->insert($this->exact($row));
    }

    public function update(array $key, array $values): void
    {
        $this->match($this->query(), $key)->update($this->exact($values));
    }

    public function delete(array $key): void
    {
        $this->match($this->query(), $key)->delete();
    }

    /**
     * Leave exactly this many rows like this one.
     */
    public function setCount(array $row, int $count): void
    {
        $like = $this->findAny([$this->comparable($row)]);
        $others = array_filter($like, fn (array $found) => $found != $row);

        if ($like) {
            $this->delete($this->comparable($row));
        }

        foreach ([...$others, ...array_fill(0, $count, $row)] as $insert) {
            $this->insert($insert);
        }
    }

    public function hasColumn(string $column): bool
    {
        return isset($this->columns()[$column]);
    }

    private function match(Builder $query, array $values): Builder
    {
        foreach ($this->exact($values) as $column => $value) {
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }

        return $query;
    }

    public function baseName(): string
    {
        return substr($this->name, (int) strrpos('.'.$this->name, '.'));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function columns(): array
    {
        return $this->schema->columns ??= array_column($this->connection->getSchemaBuilder()->getColumns($this->name), null, 'name');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function indexes(): array
    {
        return $this->schema->indexes ??= $this->readIndexes();
    }

    /**
     * The unique ones that do not cover the whole table ("where deleted_at is null") or that are
     * on an expression ("lower(email)") limit the values too, but two rows can have the same ones
     * in those columns.
     *
     * @return list<array<string, mixed>>
     */
    private function readIndexes(): array
    {
        $indexes = array_map(fn (array $index) => [...$index, 'limits' => $index['unique']], $this->connection->getSchemaBuilder()->getIndexes($this->name));

        if (! array_filter($indexes, fn (array $index) => $index['unique'] && ! $index['primary'])) {
            return $indexes;
        }

        $table = $this->connection->getTablePrefix().$this->baseName();

        $inexact = match ($this->connection->getDriverName()) {
            'sqlite' => $this->connection->select('select distinct il.name as name from pragma_index_list(?) il, pragma_index_info(il.name) ii where il."partial" = 1 or ii.name is null', [$table], false),
            'pgsql' => $this->connection->select('select ic.relname as name from pg_index i join pg_class ic on ic.oid = i.indexrelid where i.indrelid = ?::regclass and (i.indpred is not null or i.indexprs is not null)', [$this->connection->getQueryGrammar()->wrapTable($this->name)], false),
            'mysql' => $this->connection->select('select distinct index_name as name from information_schema.statistics where table_schema = coalesce(?, schema()) and table_name = ? and column_name is null', [str_contains($this->name, '.') ? strstr($this->name, '.', true) : null, $table], false),
            default => [],
        };
        $names = array_map(strtolower(...), array_column($inexact, 'name'));

        return array_map(fn (array $index) => [...$index, 'unique' => $index['unique'] && ! in_array($index['name'], $names, true)], $indexes);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function readForeignKeys(): array
    {
        $schema = $this->connection->getSchemaBuilder();
        $prefix = $this->connection->getTablePrefix();
        $keys = [];

        foreach ($this->tablesWithForeignKeys() as $table) {
            if ($prefix && ! str_starts_with($table, $prefix)) {
                continue;
            }

            $name = substr($table, strlen($prefix));

            foreach ($schema->getForeignKeys($name) as $key) {
                $keys[$key['foreign_table']][] = [...$key, 'table' => $name];
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function tablesWithForeignKeys(): array
    {
        // Asking table by table is slow on a remote MySQL with many tables
        if (in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return array_column($this->connection->select(
                'select distinct table_name as name from information_schema.key_column_usage where table_schema = database() and referenced_table_name is not null',
                [],
                false,
            ), 'name');
        }

        $schema = $this->connection->getSchemaBuilder();

        return array_column($schema->getTables($schema->getCurrentSchemaListing()), 'name');
    }
}
