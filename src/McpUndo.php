<?php

namespace Metalinked\McpUndo;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Models\Change;
use PDOException;
use Throwable;

class McpUndo
{
    use DetectsConcurrencyErrors;

    private ?Closure $authorizer = null;

    private ?Closure $clientResolver = null;

    /** @var list<Closure(Change): ?string> */
    private array $blockers = [];

    /** @var list<Closure(Change, Change): mixed> */
    private array $afterReverting = [];

    /**
     * Run the callback inside a transaction and log everything it writes.
     * Returns null when nothing changed. Without a user, the authenticated one is used.
     *
     * @param  Closure(Recorder): mixed  $callback
     * @param  Model|null  $subject  The main record of the change. Defaults to the first one written.
     */
    public function record(
        string $tool,
        Closure $callback,
        ?string $summary = null,
        ?Model $subject = null,
        ?Authenticatable $user = null,
        ?string $client = null,
    ): ?Change {
        $capture = app(Capture::class);

        [$change, $unrecorded] = $capture->suspend(fn () => (new Change)->getConnection()->transaction(function () use ($tool, $callback, $summary, $subject, $user, $client) {
            $tracker = new Tracker;
            app(Capture::class)->track($tracker, fn () => $callback(new Recorder));
            $entries = $tracker->entries();
            $unrecorded = $tracker->unrecorded();

            return [$entries ? $this->log($entries, $tool, $summary, $subject, $user, $client, ['unrecorded' => $unrecorded ?: null]) : null, $unrecorded];
        }));

        $this->warn($tool, $unrecorded);
        $capture->note($change, $unrecorded);

        if ($change) {
            $this->prune();
        }

        return $change;
    }

    /**
     * @internal
     *
     * @param  array<string, string>  $unrecorded
     */
    public function warn(string $tool, array $unrecorded): void
    {
        if ($unrecorded) {
            Log::warning("mcp-undo: {$tool} wrote to ".implode(', ', array_keys($unrecorded)).' without it being recorded.');
        }
    }

    /**
     * Log what automatic recording saw during a tool call.
     *
     * @internal
     *
     * @param  list<array<string, mixed>>  $entries
     * @param  array<string, string>  $unrecorded
     */
    public function logEntries(array $entries, string $tool, array $unrecorded = []): Change
    {
        $others = count($entries) - 1;
        $main = $this->mainEntry($entries, null);
        $summary = Entry::subject($main)['action'].' '.Entry::describe($main).($others ? " and $others more" : '');

        $change = app(Capture::class)->suspend(fn () => $this->log($entries, $tool, $summary, null, null, null, ['unrecorded' => $unrecorded ?: null]));
        $this->prune();

        return $change;
    }

    /**
     * Whether an undo is running, or a queued job that came out of one. For listeners that
     * call other services, which the package cannot stop.
     */
    public function isReverting(): bool
    {
        return app(Reverting::class)->isActive();
    }

    /**
     * Put back the values from before the change, and log the undo as a new change. Without
     * authorize it does not ask whether the user may do it. The MCP tool always asks.
     *
     * @throws CannotRevert
     */
    public function revert(Change|int $change, string $tool = 'manual', ?Authenticatable $user = null, ?string $client = null, bool $authorize = false): Change
    {
        $id = $change instanceof Change ? $change->getKey() : $change;
        $revert = fn () => (new Change)->getConnection()->transaction(function () use ($id, $tool, $user, $client, $authorize) {
            // Locked, so two reverts of the same change cannot both run
            $log = Change::query()->lockForUpdate()->find($id)
                ?? throw new CannotRevert("No change with id {$id} was found.");

            if ($authorize && ! $this->allows($user, $log)) {
                throw new CannotRevert("No change with id {$id} was found.");
            }

            try {
                $reverter = new Reverter($log, app(Capture::class), $authorize && $user ? new Access($user) : null, $this->blockers, $authorize ? fn (Change $other) => $this->allows($user, $other) : null);
            } catch (DecryptException $e) {
                throw new CannotRevert("Change #{$log->id} cannot be undone: it was encrypted with another application key.", previous: $e);
            }

            $undo = fn () => $this->finish($log, $this->entriesOf($reverter, $log), $tool, $user, $client);

            // Records on other connections go back whole or not at all too
            foreach (array_diff_key($reverter->connections(), [$log->getConnection()->getName() => true]) as $connection) {
                $undo = fn () => $connection->transaction($undo);
            }

            return $undo();
        }, 3);

        try {
            return app(Reverting::class)->run(fn () => app(Capture::class)->suspend($revert));
        } catch (PDOException $e) {
            if ((new Change)->getConnection()->transactionLevel() > 0 || ! $this->causedByConcurrencyError($e)) {
                throw $e;
            }

            throw new CannotRevert("Change #{$id} was not undone: the database is busy with the same records. Try again.", previous: $e);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entriesOf(Reverter $reverter, Change $log): array
    {
        try {
            return $reverter->revert();
        } catch (QueryException $e) {
            // The transaction is gone: start again
            if ($this->causedByConcurrencyError($e)) {
                throw $e;
            }

            // For example, a unique value taken or a related record deleted since
            report($e);

            throw new CannotRevert("Change #{$log->id} cannot be undone: the database refused to restore the previous values.", previous: $e);
        }
    }

    /**
     * Log an undo, and run what the application does after it.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private function finish(Change $log, array $entries, string $tool, ?Authenticatable $user, ?string $client): Change
    {
        $undo = $this->log(
            $entries,
            $tool,
            "Undo #{$log->id}: {$log->summary}",
            null,
            $user,
            $client,
            ['action' => Change::REVERT, 'subject_type' => $log->subject_type, 'subject_id' => $log->subject_id],
        );

        $log->update(['reverted_by_id' => $undo->id]);

        foreach ($this->afterReverting as $callback) {
            $this->finishReverting($callback, $undo, $log);
        }

        return $undo;
    }

    /**
     * The latest changes the user is allowed to see, newest first.
     *
     * @return Collection<int, Change>
     */
    public function changesFor(?Authenticatable $user, int $limit = 20): Collection
    {
        if (! $this->authorizer) {
            return Change::query()
                ->where('user_id', $this->userId($user))
                ->when($user, fn (Builder $query, Authenticatable $user) => $query->where(
                    fn (Builder $query) => $query->whereNull('user_type')->orWhere('user_type', Change::typeOfUser($user))
                ))
                ->latest('id')
                ->limit($limit)
                ->get()
                ->toBase();
        }

        return Change::query()
            ->lazyByIdDesc(100)
            ->filter(fn (Change $change) => $this->allows($user, $change))
            ->take($limit)
            ->values()
            ->collect();
    }

    // By default each user sees and undoes only their own changes
    public function allows(?Authenticatable $user, Change $change): bool
    {
        return $this->authorizer
            ? (bool) ($this->authorizer)($user, $change)
            : $change->isBy($user);
    }

    /**
     * @param  Closure(?Authenticatable, Change): bool  $callback
     */
    public function authorizeUsing(Closure $callback): void
    {
        $this->authorizer = $callback;
    }

    /**
     * Refuse the undo of a change, whatever it wrote and however. The callback gets the change
     * and returns the reason, or null to let it be undone. Each call adds one more, and the
     * first reason is enough.
     *
     * @param  Closure(Change): ?string  $callback
     */
    public function blockRevertUsing(Closure $callback): void
    {
        $this->blockers[] = $callback;
    }

    /**
     * Run something when an undo is done, before its transaction is committed. The callback
     * gets the undo and the change it undid, and what it writes becomes part of the undo. Each
     * call adds one more. They run in order, and see what the ones before wrote.
     *
     * @param  Closure(Change, Change): mixed  $callback
     */
    public function afterReverting(Closure $callback): void
    {
        $this->afterReverting[] = $callback;
    }

    private function finishReverting(Closure $callback, Change $undo, Change $original): void
    {
        $tracker = new Tracker;
        app(Capture::class)->track($tracker, fn () => $callback($undo, $original));

        // So the log, and what the agent is told, is how the records really ended up
        if ($entries = $tracker->entries()) {
            $undo->entries = Entry::merge($undo->entries, $entries);
        }

        if ($unrecorded = $tracker->unrecorded()) {
            $undo->unrecorded = [...$undo->unrecorded ?? [], ...$unrecorded];
        }

        $undo->save();
    }

    /**
     * Name the AI client behind a change, for example from the OAuth client of the token.
     *
     * @param  Closure(?Authenticatable): ?string  $callback
     */
    public function resolveClientUsing(Closure $callback): void
    {
        $this->clientResolver = $callback;
    }

    /**
     * Each new change takes some old ones with it, so the log stays small even where nobody
     * runs the scheduler.
     */
    private function prune(): void
    {
        $days = (int) config('mcp-undo.keep_days');

        // In a transaction of the application a deadlock here would undo its writes, and it has to
        // know. The next change cleans up instead
        if ($days < 1 || (new Change)->getConnection()->transactionLevel() > 0) {
            return;
        }

        try {
            app(Capture::class)->suspend(fn () => Change::prune($days, 100));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function userId(?Authenticatable $user): ?string
    {
        return $user ? (string) $user->getAuthIdentifier() : null;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  array<string, mixed>  $attributes
     */
    private function log(
        array $entries,
        string $tool,
        ?string $summary,
        ?Model $subject,
        ?Authenticatable $user,
        ?string $client,
        array $attributes = [],
    ): Change {
        $user ??= auth()->user();

        if ($user && ($attributes['action'] ?? null) !== Change::REVERT) {
            $entries = (new Access($user))->note($entries);
        }

        $main = $this->mainEntry($entries, $subject);
        ['action' => $action, 'type' => $type, 'id' => $id] = Entry::subject($main);

        if ($subject) {
            // The subject itself may not be among what was written
            $action = [$type, (string) $id] === [Snapshot::typeOf($subject), (string) $subject->getKey()] ? $action : Change::UPDATE;
            [$type, $id] = [Snapshot::typeOf($subject), $subject->getKey()];
        }

        return Change::query()->create([
            'user_id' => $this->userId($user),
            'user_type' => $user ? Change::typeOfUser($user) : null,
            'client' => $client ?? ($this->clientResolver ? ($this->clientResolver)($user) : null),
            'tool' => $tool,
            'action' => $action,
            'subject_type' => $type,
            'subject_id' => $id === null ? null : (string) Entry::readable($id),
            'summary' => Str::limit($summary ?? $action.' '.($type ? class_basename($type).' #'.Entry::readable($id) : Entry::describe($main)), 250),
            'entries' => $entries,
            ...$attributes,
        ]);
    }

    /**
     * The entry that says what kind of change this is: the subject's, or the first row written.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return array<string, mixed>
     */
    private function mainEntry(array $entries, ?Model $subject): array
    {
        $rows = array_values(array_filter($entries, fn (array $entry) => isset($entry['model'])));

        foreach ($rows as $entry) {
            if ($subject && $entry['model'] === Snapshot::typeOf($subject) && (string) $entry['id'] === (string) $subject->getKey()) {
                return $entry;
            }
        }

        return $rows[0] ?? $entries[0];
    }
}
