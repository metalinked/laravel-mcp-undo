<?php

namespace Metalinked\McpUndo\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Metalinked\McpUndo\Entry;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Models;
use Metalinked\McpUndo\Snapshot;
use Metalinked\McpUndo\Stream;
use Metalinked\McpUndo\Table;
use WeakMap;

/**
 * One logged change. `entries` has one item per row touched, with the raw values before and
 * after. `unrecorded` says which tables were also written in a way that cannot be undone.
 *
 * @property int $id
 * @property string|null $user_id
 * @property string|null $user_type The table of the user, or their class if they have none
 * @property string|null $client
 * @property string $tool
 * @property string $action
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $summary
 * @property list<array<string, mixed>> $entries
 * @property array<string, string>|null $unrecorded
 * @property int|null $reverted_by_id
 * @property Carbon|null $created_at
 */
class Change extends Model
{
    public const CREATE = 'create';

    public const UPDATE = 'update';

    public const DELETE = 'delete';

    public const REVERT = 'revert';

    protected $guarded = [];

    /**
     * What was read of the entries of each change, since decrypting them takes time. Outside the
     * model, which can be serialized, and only good for the same stored value.
     *
     * @var WeakMap<self, array{from: string, entries: list<Entry>, records: array<string, array<string, list<Entry>>>}>|null
     */
    private static ?WeakMap $read = null;

    public function getTable(): string
    {
        return config('mcp-undo.table', 'mcp_undo_changes');
    }

    protected function casts(): array
    {
        return [
            'entries' => EntriesCast::class,
            'unrecorded' => 'array',
            'reverted_by_id' => 'integer',
        ];
    }

    public static function typeOfUser(Authenticatable $user): string
    {
        return $user instanceof Model ? $user->getTable() : $user::class;
    }

    /**
     * Whether this user made the change. Without a user, whether it was made without one.
     */
    public function isBy(?Authenticatable $user): bool
    {
        if (! $user) {
            return $this->user_id === null;
        }

        // Before 0.5 the table was not kept
        return $this->user_id === (string) $user->getAuthIdentifier()
            && in_array($this->user_type, [null, self::typeOfUser($user)], true);
    }

    /**
     * Delete up to this many of the changes older than the given days.
     */
    public static function prune(int $days, int $limit): int
    {
        $ids = static::query()->where('created_at', '<', now()->subDays($days))->orderBy('created_at')->limit($limit)->pluck('id');

        return $ids->isEmpty() ? 0 : static::query()->whereKey($ids)->delete();
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws DecryptException When it was encrypted with another application key
     */
    public function readEntries(): array
    {
        return $this->entries;
    }

    /**
     * The records it wrote, and those whose many-to-many relations it changed: each one once,
     * as it is now, or as it was if it is gone. Rows of tables without a model are not here.
     *
     * @return Collection<int, Model>
     */
    public function affectedModels(): Collection
    {
        return Models::behind($this->readable());
    }

    /**
     * Whether it wrote this record, or this column of it. Creating or deleting a record
     * writes all of them.
     */
    public function wrote(Model $record, ?string $column = null): bool
    {
        foreach ($this->about($record) as $entry) {
            if ($column === null || array_key_exists($column, $entry->data['before'] ?? $entry->data['after'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * What this column of the record had before the change, as the database holds it, without
     * casts. Null when the change did not write the column, or created the record.
     */
    public function before(Model $record, string $column): mixed
    {
        return ($this->about($record)[0] ?? null)?->data['before'][$column] ?? null;
    }

    /**
     * @return list<Entry>
     */
    private function about(Model $record): array
    {
        $entries = $this->readable();
        $name = $record->getKeyName();
        $id = Stream::contents($record->getRawOriginal($name));
        $table = Table::of($record->getConnection(), $record->getTable())->id();
        $read = self::$read[$this];

        if (! isset($read['records']["$table|$name"])) {
            $read['records']["$table|$name"] = [];

            foreach ($entries as $entry) {
                if ($entry->table->id() === $table && ($key = $entry->keyFor($name)) !== null) {
                    $read['records']["$table|$name"][(string) $key][] = $entry;
                }
            }

            self::$read[$this] = $read;
        }

        return $id === null ? [] : $read['records']["$table|$name"][(string) $id] ?? [];
    }

    /**
     * @return list<Entry> Those whose model is still in the application
     */
    private function readable(): array
    {
        self::$read ??= new WeakMap;
        $stored = (string) $this->getAttributes()['entries'];

        if ((self::$read[$this]['from'] ?? null) === $stored) {
            return self::$read[$this]['entries'];
        }

        $entries = [];

        foreach ($this->entries as $entry) {
            try {
                isset($entry['relation']) && Snapshot::newModel($entry['relation']['model']);
                $entries[] = new Entry($entry);
            } catch (CannotRevert) {
                // Removed since
            }
        }

        self::$read[$this] = ['from' => $stored, 'entries' => $entries, 'records' => []];

        return $entries;
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverted_by_id');
    }
}
