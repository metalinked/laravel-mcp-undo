<?php

namespace Metalinked\McpUndo;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Processors\Processor;
use Illuminate\Events\NullDispatcher;

/**
 * A statement that is about to write: which rows, which columns, and who sent it.
 *
 * Laravel only announces the SQL. The query builder that made it, and the model or relation
 * behind it, are objects further up the call stack, so they are taken from there instead of
 * being guessed from the text.
 */
final class Write
{
    /** @var 'insert'|'upsert'|'update'|'delete'|null Null when it cannot be recorded */
    public ?string $verb = null;

    /** @var list<array<string, mixed>> Rows to insert */
    public array $rows = [];

    /** @var list<string> Columns an update sets */
    public array $columns = [];

    /** @var (Closure(int): list<object|array>)|null Finds the rows an update or a delete will touch, up to a limit */
    public ?Closure $matching = null;

    /** Whether it empties the table, and on PostgreSQL every table that points at it */
    public bool $truncates = false;

    public ?Model $model = null;

    /** Whether the application's model events run for it */
    public bool $events = false;

    public ?BelongsToMany $relation = null;

    /** @var list<string> Other tables that the same statement writes */
    public array $otherTables = [];

    private function __construct(public readonly Connection $connection, public readonly ?string $table) {}

    public static function from(string $sql, array $bindings, Connection $connection): ?self
    {
        if (! $verb = Sql::verb($sql)) {
            return null;
        }

        $frames = self::callers();
        $query = $frames[0]['object'] ?? null;

        if (! $query instanceof Builder) {
            return self::raw($verb, $sql, $bindings, $connection);
        }

        $from = $query->from instanceof Expression ? (string) $query->from->getValue($query->getGrammar()) : (string) $query->from;
        [$table, $alias] = [...preg_split('/\s+(?:as\s+)?/i', trim($from), 2), null];

        $write = new self($connection, $table);
        $write->readOrigin(array_slice($frames, 1));
        $values = $frames[0]['args'][0] ?? [];

        switch ($frames[0]['function']) {
            case 'insert':
                $write->verb = 'insert';
                $write->rows = self::listOfRows($values);
                break;

            case 'insertGetId':
                $columns = Sql::insertColumns($sql);
                $write->verb = 'insert';
                // Expressions have no binding, so the values cannot be told apart
                $write->rows = [count($columns) === count($values) ? array_combine($columns, $values) : []];
                break;

            case 'insertOrIgnore':
            case 'insertOrIgnoreReturning':
            case 'upsert':
                $write->verb = 'upsert';
                $write->rows = self::listOfRows($values);

                foreach ($frames[0]['function'] === 'upsert' ? $frames[0]['args'][2] ?? array_keys($write->rows[0]) : [] as $key => $value) {
                    $write->columns[] = is_int($key) ? $value : $key;
                }
                break;

            case 'update':
            case 'updateFrom':
                $write->verb = 'update';
                $write->readColumns(array_keys(is_array($values) ? $values : $values->all()), [$table, $alias]);
                $write->matching = self::matching($query, $alias ?? $table);
                break;

            case 'delete':
            case 'truncate':
                $write->verb = 'delete';
                $write->truncates = $verb === 'truncate';
                $write->matching = self::matching($query, $alias ?? $table);
                break;
        }

        return $write;
    }

    private static function raw(string $verb, string $sql, array $bindings, Connection $connection): self
    {
        $write = new self($connection, Sql::table($sql, $connection));

        if ($verb === 'insert' && $rows = Sql::rows($sql, $bindings, $connection)) {
            $write->verb = 'insert';
            $write->rows = $rows;
        } elseif (in_array($verb, ['update', 'delete'], true) && $target = Sql::target($sql, $bindings, $connection)) {
            $write->verb = $verb;
            $write->columns = $target['columns'];
            $write->matching = fn (int $limit) => Stream::borrow($target['bindings'], function () use ($limit, $target, $connection) {
                $count = Stream::borrow($target['bindings'], fn () => $connection->selectOne("select count(*) as total from (select 1 from {$target['from']}) as mcp_undo_rows", $target['bindings'], false));

                $lock = $connection->getDriverName() === 'sqlite' ? '' : ' for update';

                return $count->total >= $limit
                    ? array_fill(0, $limit, [])
                    : $connection->select("select * from {$target['from']}{$lock}", $target['bindings'], false);
            });
        }

        return $write;
    }

    /**
     * The call stack from what asked the connection to run the statement.
     *
     * @return list<array<string, mixed>>
     */
    private static function callers(): array
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 60);
        $inside = false;

        foreach ($frames as $i => $frame) {
            $object = $frame['object'] ?? null;

            if ($object instanceof Connection) {
                $inside = true;
            } elseif ($inside && ! $object instanceof Processor) {
                return array_slice($frames, $i);
            }
        }

        return [];
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     */
    private function readOrigin(array $frames): void
    {
        $model = null;

        foreach ($frames as $frame) {
            $object = $frame['object'] ?? null;

            if ($object instanceof EloquentBuilder && ! $model && $object->getModel()->getTable() === $this->table) {
                $model = $object->getModel();
            } elseif ($object instanceof Model && $object->getTable() === $this->table && in_array($frame['function'], ['performInsert', 'performUpdate', 'performDeleteOnModel', 'incrementOrDecrement'], true)) {
                $model = $object;
                $this->events = ($events = Model::getEventDispatcher()) !== null && ! $events instanceof NullDispatcher;
            } elseif ($object instanceof BelongsToMany && $object->getTable() === $this->table) {
                $this->relation = $object;
                break;
            }
        }

        // Without a key of its own, or in another place than usual, the table says more than the model
        if ($model && ! $model instanceof Pivot && self::isName($model->getKeyName())) {
            $fresh = new ($model::class);

            if ($fresh->getTable() === $this->table && $fresh->getConnection() === $this->connection) {
                $this->model = $fresh;
            }
        }
    }

    // Packages for composite keys answer with an array
    private static function isName(mixed $key): bool
    {
        return is_string($key) && $key !== '';
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string|null>  $names
     */
    private function readColumns(array $columns, array $names): void
    {
        foreach ($columns as $column) {
            // A JSON path: "meta->title"
            $column = explode('->', $column)[0];
            $dot = strrpos($column, '.');
            $owner = $dot === false ? null : substr($column, 0, $dot);

            if ($owner !== null && ! in_array($owner, $names, true)) {
                $this->otherTables[] = $owner;
            } else {
                $this->columns[] = $dot === false ? $column : substr($column, $dot + 1);
            }
        }
    }

    private static function matching(Builder $query, string $name): Closure
    {
        $query = clone $query;

        return function (int $limit) use ($query, $name) {
            $connection = $query->getConnection();
            $query = (clone $query)->select($name.'.*')->useWritePdo();

            // PostgreSQL cannot lock the optional side of a join
            if (! $query->joins || ! $connection instanceof PostgresConnection) {
                $query->lockForUpdate();
            }

            // Without an order nobody knows which rows a limit takes, so look at all of them
            if ($query->limit === null || ! $query->orders) {
                $query->offset = null;
                $query->limit($limit);
            }

            return Stream::borrow($query->getBindings(), fn () => $query->get()->all());
        };
    }

    private static function listOfRows(array $values): array
    {
        return is_array(reset($values)) ? array_values($values) : [$values];
    }
}
