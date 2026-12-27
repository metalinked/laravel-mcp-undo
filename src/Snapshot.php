<?php

namespace Metalinked\McpUndo;

use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Models\Change;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Compares rows as the database holds them, and finds the models behind them.
 */
class Snapshot
{
    // Here and not in the config, so that an application with the config published gets the new ones
    private const IGNORED_TABLES = [
        'activity_log', 'audits', 'authentication_log', 'pulse_aggregates', 'pulse_entries', 'pulse_values', 'revisions',
        'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations',
        'oauth_access_tokens', 'oauth_refresh_tokens', 'personal_access_tokens', 'sessions',
        'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring',
    ];

    /**
     * The model's relation methods of the given kinds, found by their return type.
     *
     * @param  class-string  ...$kinds
     * @return list<string>
     */
    public static function relationNames(Model $model, string ...$kinds): array
    {
        $methods = array_filter((new ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC), function (ReflectionMethod $method) use ($kinds) {
            $type = $method->getReturnType();

            return ! $method->isStatic()
                && $method->getNumberOfParameters() === 0
                && $type instanceof ReflectionNamedType
                && array_filter($kinds, fn (string $kind) => is_a($type->getName(), $kind, true));
        });

        return array_values(array_map(fn (ReflectionMethod $method) => $method->getName(), $methods));
    }

    // Tables that Laravel and its packages write on their own, and those of the application's config
    public static function isIgnoredTable(string $table): bool
    {
        $table = substr($table, (int) strrpos('.'.$table, '.'));

        // Emptying a table on SQLite also resets its counter
        if (str_starts_with($table, 'sqlite_') || $table === (new Change)->getTable()) {
            return true;
        }

        return in_array($table, [...self::IGNORED_TABLES, ...config('mcp-undo.ignore_tables', []), config('activitylog.table_name')], true)
            && ! in_array($table, config('mcp-undo.record_tables', []), true);
    }

    /**
     * @return list<string>
     */
    public static function ignored(?Model $model): array
    {
        $timestamps = match (true) {
            $model === null => ['created_at', 'updated_at'],
            $model->usesTimestamps() => [$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()],
            default => [],
        };

        return array_values(array_filter([...$timestamps, ...config('mcp-undo.ignore', [])]));
    }

    /**
     * The columns that differ between two sets of values.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $current
     * @param  list<string>  $ignored
     * @return list<string>
     */
    public static function differences(array $expected, array $current, array $ignored = []): array
    {
        return array_values(array_filter(
            array_keys(array_diff_key($expected, array_flip($ignored))),
            fn (string $column) => ! self::same($expected[$column], $current[$column] ?? null),
        ));
    }

    // Drivers return numbers as strings or ints, and MySQL reformats JSON columns
    public static function same(mixed $a, mixed $b): bool
    {
        $a = is_bool($a) ? (int) $a : $a;
        $b = is_bool($b) ? (int) $b : $b;

        if ($a === $b || (is_scalar($a) && is_scalar($b) && (string) $a === (string) $b)) {
            return true;
        }

        if (is_string($a) && is_string($b) && in_array($a[0] ?? '', ['[', '{'], true)) {
            $decoded = self::canonicalJson($a);

            return $decoded !== null && $decoded === self::canonicalJson($b);
        }

        return false;
    }

    // Ignores key order and spacing, but keeps types: null, 0, false and "0" all differ
    private static function canonicalJson(string $json): ?string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (is_object($value)) {
                $properties = get_object_vars($value);
                ksort($properties, SORT_STRING);

                return (object) array_map($sort, $properties);
            }

            return is_array($value) ? array_map($sort, $value) : $value;
        };

        $decoded = json_decode($json);

        return json_last_error() === JSON_ERROR_NONE ? serialize($sort($decoded)) : null;
    }

    /**
     * The name of a model in a log entry. An application that enforces its morph map may have
     * models that are not in it, because they are in no polymorphic relation.
     */
    public static function typeOf(Model $model): string
    {
        try {
            return $model->getMorphClass();
        } catch (ClassMorphViolationException) {
            return $model::class;
        }
    }

    /**
     * A new instance of the model named in a log entry (a class name or a morph alias).
     */
    public static function newModel(string $type): Model
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_subclass_of($class, Model::class)) {
            throw new CannotRevert("The model {$type} no longer exists in the application.");
        }

        return new $class;
    }
}
