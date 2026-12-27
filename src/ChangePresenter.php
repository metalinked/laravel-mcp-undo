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

    // A whole answer. Clients cut or refuse a longer one, and the agent has to read all of it
    private const SIZE = 40_000;

    /**
     * Several changes in one answer. When they are too long, the last rows are left out.
     *
     * @param  iterable<Change>  $changes
     * @return list<array<string, mixed>>
     */
    public static function presentAll(iterable $changes): array
    {
        $left = self::SIZE;
        $presented = [];

        foreach ($changes as $change) {
            $data = self::present($change);
            $kept = [];

            foreach ($data['changes'] as $entry) {
                $left -= strlen((string) json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

                if ($left < 0) {
                    break;
                }

                $kept[] = $entry;
            }

            if ($more = ($data['more_changes'] ?? 0) + count($data['changes']) - count($kept)) {
                $data['more_changes'] = $more;
            }

            $presented[] = [...$data, 'changes' => $kept];
        }

        return $presented;
    }

    public static function present(Change $change, bool $whole = false): array
    {
        try {
            $entries = $change->readEntries();
            $problem = $change->unrecorded;
        } catch (DecryptException) {
            $entries = [];
            $problem = ['values' => 'encrypted with another application key'];
        }

        $models = [];

        return [
            'id' => $change->id,
            'at' => $change->created_at?->toIso8601String(),
            'tool' => $change->tool,
            'client' => $change->client,
            'action' => $change->action,
            'summary' => $change->summary,
            'reverted_by_id' => $change->reverted_by_id,
            'changes' => array_map(function (array $entry) use ($whole, &$models) {
                return self::entry($entry, $whole, $models);
            }, array_slice($entries, 0, self::ROWS)),
        ] + (count($entries) > self::ROWS ? ['more_changes' => count($entries) - self::ROWS] : [])
            + ($problem ? ['cannot_be_undone' => $problem] : []);
    }

    /**
     * @param  array<string, list<Model>>  $models  Those of each table already looked for
     */
    private static function entry(array $entry, bool $whole, array &$models): array
    {
        try {
            // A row can be written without its model, and its private columns are the same
            $known = isset($entry['model'])
                ? [Snapshot::newModel($entry['model'])]
                : $models[$entry['connection'].'|'.$entry['table']] ??= Models::ofTable($entry['connection'], $entry['table']);
        } catch (CannotRevert) {
            // The model was removed from the app, so its hidden columns are unknown
            unset($entry['before'], $entry['after']);

            return $entry;
        }

        foreach (['before', 'after'] as $side) {
            $entry[$side] = $entry[$side] === null ? null : self::redact($entry[$side], $known);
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

    /**
     * @param  list<Model>  $models
     */
    private static function redact(array $values, array $models): array
    {
        $hidden = array_merge(config('mcp-undo.redact', []), ...array_map(fn (Model $model) => $model->getHidden(), $models));

        foreach ($values as $column => $value) {
            if (in_array($column, $hidden, true)
                || array_filter($models, fn (Model $model) => $model->getVisible() && ! in_array($column, $model->getVisible(), true))
                // Without a model nothing says which columns are private
                || (! $models && preg_match('/password|secret|token|api_?key/i', $column))) {
                $values[$column] = '[hidden]';
            }
        }

        return $values;
    }
}
