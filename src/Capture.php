<?php

namespace Metalinked\McpUndo;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Metalinked\McpUndo\Models\Change;
use Throwable;
use WeakMap;

/**
 * Watches the database connections and passes what is written to the current tracker: the
 * one of the tool call, of a record() block or of an undo.
 */
class Capture
{
    /** @var list<Tracker|null> The last one is listening. Null means nobody is */
    private array $trackers = [];

    /** @var list<array{id: ?int, unrecorded: array<string, string>}> What the tool recorded by hand */
    private array $noted = [];

    private bool $busy = false;

    // Static: under Octane there is a new instance per request, but connections live on
    /** @var WeakMap<Connection, true>|null */
    private static ?WeakMap $hooked = null;

    public function start(): void
    {
        $this->trackers = [new Tracker];
        $this->noted = [];
        array_map($this->hook(...), DB::getConnections());
    }

    /**
     * @return array{entries: list<array<string, mixed>>, noted: list<array{id: ?int, unrecorded: array<string, string>}>, unrecorded: array<string, string>}
     */
    public function stop(): array
    {
        $tracker = $this->trackers[0];
        $this->trackers = [];

        return ['entries' => $tracker->entries(), 'noted' => $this->noted, 'unrecorded' => $tracker->unrecorded()];
    }

    public function isActive(): bool
    {
        return $this->trackers !== [];
    }

    /**
     * Pass what the callback writes to this tracker only.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function track(?Tracker $tracker, Closure $callback): mixed
    {
        array_map($this->hook(...), DB::getConnections());
        $this->trackers[] = $tracker;

        try {
            return $callback();
        } finally {
            array_pop($this->trackers);
        }
    }

    /**
     * Run something that does its own logging.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function suspend(Closure $callback): mixed
    {
        return $this->track(null, $callback);
    }

    /**
     * What the tool itself logged, to tell the agent about it too.
     *
     * @param  array<string, string>  $unrecorded
     */
    public function note(?Change $change, array $unrecorded): void
    {
        if ($this->isActive() && ($change || $unrecorded)) {
            $this->noted[] = ['id' => $change?->id, 'unrecorded' => $unrecorded];
        }
    }

    public function hook(Connection $connection): void
    {
        self::$hooked ??= new WeakMap;

        if (isset(self::$hooked[$connection])) {
            return;
        }

        self::$hooked[$connection] = true;

        $connection->beforeExecuting(static function (string $sql, array $bindings, Connection $connection) {
            app(self::class)->observe($sql, $bindings, $connection, false);
        });
    }

    /**
     * Called when a transaction begins, right before it commits, while its rows are still
     * locked, and right after it is rolled back.
     *
     * @param  'began'|'read'|'rolledBack'  $step
     */
    public function transaction(string $step, Connection $connection): void
    {
        $tracker = end($this->trackers) ?: null;

        if (! $tracker || $this->busy) {
            return;
        }

        $this->busy = true;

        try {
            match ($step) {
                'began' => $tracker->began($connection),
                'read' => $tracker->read(),
                'rolledBack' => $tracker->rolledBack($connection),
            };
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Called right before and right after every statement.
     */
    public function observe(string $sql, array $bindings, Connection $connection, bool $done): void
    {
        $tracker = end($this->trackers) ?: null;

        if (! $tracker || $this->busy || $connection->pretending() || ! Sql::verb($sql)) {
            return;
        }

        $this->busy = true;

        try {
            if ($done) {
                $tracker->after($sql, $connection);
            } elseif (($write = Write::from($sql, $bindings, $connection)) && ! Snapshot::isIgnoredTable((string) $write->table)) {
                $tracker->before($write, $sql);
            }
        } catch (Throwable $e) {
            $tracker->failed($e, $sql, $connection);
        } finally {
            $this->busy = false;
        }
    }
}
