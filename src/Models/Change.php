<?php

namespace Metalinked\McpUndo\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One logged change. `entries` has one item per row touched, with the raw values before and
 * after. `unrecorded` says which tables were also written in a way that cannot be undone.
 *
 * @property int $id
 * @property string|null $user_id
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

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverted_by_id');
    }
}
