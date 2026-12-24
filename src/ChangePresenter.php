<?php

namespace Metalinked\McpUndo;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Models\Change;

/**
 * How a change is shown to the agent, without secrets.
 */
class ChangePresenter
{
    // A mass update can touch hundreds of rows, too many to read
    private const ROWS = 25;

    // Longer values are shortened to about this many characters
    private const LENGTH = 200;

    public static function present(Change $change, bool $whole = false): array
    {
        try {
            $entries = $change->readEntries();
            $problem = $change->unrecorded;
        } catch (DecryptException) {
            $entries = [];
            $problem = ['values' => 'encrypted with another application key'];
        }

        return [
            'id' => $change->id,
            'at' => $change->created_at?->toIso8601String(),
            'tool' => $change->tool,
            'client' => $change->client,
            'action' => $change->action,
            'summary' => $change->summary,
            'reverted_by_id' => $change->reverted_by_id,
            'changes' => array_map(fn (array $entry) => self::entry($entry, $whole), array_slice($entries, 0, self::ROWS)),
        ] + (count($entries) > self::ROWS ? ['more_changes' => count($entries) - self::ROWS] : [])
            + ($problem ? ['cannot_be_undone' => $problem] : []);
    }

    private static function entry(array $entry, bool $whole): array
    {
        try {
            $model = isset($entry['model']) ? Snapshot::newModel($entry['model']) : null;
        } catch (CannotRevert) {
            // The model was removed from the app, so its hidden columns are unknown
            unset($entry['before'], $entry['after']);

            return $entry;
        }

        foreach (['before', 'after'] as $side) {
            $entry[$side] = $entry[$side] === null ? null : self::redact($entry[$side], $model);
        }

        unset($entry['quiet'], $entry['can'], $entry['scoped'], $entry['copies'], $entry['relation']['columns']);
        array_walk_recursive($entry, fn (mixed &$value) => $value = Entry::readable($value));

        return $whole ? $entry : self::shorten($entry);
    }

    /**
     * Long texts show the part that changed, and `shortened` has their real length.
     */
    private static function shorten(array $entry): array
    {
        $shortened = [];

        foreach (array_keys(($entry['before'] ?? []) + ($entry['after'] ?? [])) as $column) {
            $values = array_filter(
                ['before' => $entry['before'][$column] ?? null, 'after' => $entry['after'][$column] ?? null],
                fn (mixed $value) => is_string($value) && mb_strlen($value) > self::LENGTH,
            );
            $start = $values ? self::firstDifference($entry['before'][$column] ?? null, $entry['after'][$column] ?? null) : 0;

            foreach ($values as $side => $value) {
                $length = mb_strlen($value);
                // Some words before the difference, to see where it is
                $from = max(0, min($start - 40, $length - self::LENGTH));
                $entry[$side][$column] = ($from ? '…' : '').mb_substr($value, $from, self::LENGTH).($from + self::LENGTH < $length ? '…' : '');
                $shortened[$side][$column] = $length;
            }
        }

        return $entry + ($shortened ? ['shortened' => $shortened] : []);
    }

    private static function firstDifference(mixed $before, mixed $after): int
    {
        if (! is_string($before) || ! is_string($after)) {
            return 0;
        }

        $bytes = strspn($before ^ $after, "\0");

        return mb_strlen(mb_strcut($before, 0, $bytes));
    }

    private static function redact(array $values, ?Model $model): array
    {
        $hidden = [...config('mcp-undo.redact', []), ...($model?->getHidden() ?? [])];
        $visible = $model?->getVisible() ?? [];

        foreach ($values as $column => $value) {
            if (in_array($column, $hidden, true)
                || ($visible && ! in_array($column, $visible, true))
                // Without a model nothing says which columns are private
                || (! $model && preg_match('/password|secret|token|api_?key/i', $column))) {
                $values[$column] = '[hidden]';
            }
        }

        return $values;
    }
}
