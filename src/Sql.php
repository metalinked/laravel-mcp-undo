<?php

namespace Metalinked\McpUndo;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;

/**
 * Reads statements written by hand (DB::update('update ...')). Only the simple shapes: for
 * anything else it returns null, and the write is reported as not recorded.
 */
final class Sql
{
    private const NAME = '((?:[`"\[]?\w+[`"\]]?\.)?[`"\[]?\w+[`"\]]?)';

    /**
     * What the statement does, or null when it doesn't write.
     */
    public static function verb(string $sql): ?string
    {
        $sql = preg_replace('~^(\s|\(|/\*.*?\*/|--[^\n]*\n)+~s', '', $sql);

        if (preg_match('/^with\b/i', $sql)) {
            return preg_match('/\b(insert\s+into|update\s+\S+\s+set|delete\s+from)\b/i', $sql) ? 'with' : null;
        }

        return preg_match('/^(insert|replace|update|delete|truncate|merge|call|load|copy|create|alter|drop|rename)\b/i', $sql, $match) ? strtolower($match[1]) : null;
    }

    public static function table(string $sql, Connection $connection): ?string
    {
        if (! preg_match('/^\s*(?:insert(?:\s+or\s+\w+|\s+ignore)?\s+into|replace\s+into|update|delete\s+from|truncate(?:\s+table)?)\s+'.self::NAME.'/i', $sql, $match)) {
            return null;
        }

        $name = str_replace(['`', '"', '[', ']'], '', $match[1]);
        $prefix = $connection->getTablePrefix();

        return $prefix && str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
    }

    /**
     * The columns an update sets, and the query that finds the rows an update or a delete will touch.
     *
     * @return array{columns: list<string>, from: string, bindings: array}|null
     */
    public static function target(string $sql, array $bindings, Connection $connection): ?array
    {
        $sql = rtrim($sql, "; \n\r\t");

        if (self::hasOtherQuotes($sql, $connection)) {
            return null;
        }

        $mask = self::mask($sql, $connection);

        if (preg_match('/;|--|\/\*|\breturning\b|\bjoin\b|\busing\b/i', $mask) || ! preg_match('/^\s*(update|delete\s+from)\s+'.self::NAME.'/i', $sql, $head)) {
            return null;
        }

        $columns = [];
        $rest = strlen($head[0]);

        if (strtolower($head[1]) === 'update') {
            if (! preg_match('/\G\s+set\s/i', $mask, $set, 0, $rest)) {
                return null;
            }

            $start = $rest + strlen($set[0]);
            $rest = preg_match('/\s(where|order\s+by|limit)\s/i', $mask, $end, PREG_OFFSET_CAPTURE, $start) ? $end[0][1] : strlen($sql);

            // "update a set ... from b" writes one table by the rows of another
            if (preg_match('/\sfrom\s/i', substr($mask, $start, $rest - $start))) {
                return null;
            }

            foreach (self::split(substr($sql, $start, $rest - $start), substr($mask, $start, $rest - $start)) as $part) {
                if (! preg_match('/^\s*'.self::NAME.'\s*=/', $part, $column)) {
                    return null;
                }

                $columns[] = self::bare($column[1]);
            }
        } elseif (! preg_match('/\G(\s+(where|order\s+by|limit)\s|$)/i', $mask, $none, 0, $rest)) {
            return null;
        }

        $tail = substr($sql, $rest);

        if (array_is_list($bindings)) {
            $used = array_slice($bindings, self::placeholders(substr($sql, 0, $rest), $connection));
        } else {
            $used = array_filter($bindings, fn (string $name) => preg_match('/:'.preg_quote(ltrim($name, ':'), '/').'\b/', $tail), ARRAY_FILTER_USE_KEY);
        }

        return ['columns' => $columns, 'from' => $head[2].' '.$tail, 'bindings' => $used];
    }

    /**
     * The rows of an "insert into t (a, b) values (?, ?), (...)".
     *
     * @return list<array<string, mixed>>|null
     */
    public static function rows(string $sql, array $bindings, Connection $connection): ?array
    {
        $sql = rtrim($sql, "; \n\r\t");

        if (self::hasOtherQuotes($sql, $connection)) {
            return null;
        }

        $mask = self::mask($sql, $connection);

        // Only the list of columns and the values are left outside the parentheses
        if (! preg_match('/^\s*insert\s+into\s+\S+\s*\(\s*\)\s*values\s*\(\s*\)(\s*,\s*\(\s*\))*$/i', preg_replace('/\x01+/', '', $mask))) {
            return null;
        }

        preg_match_all('/\((\x01*)\)/', $mask, $groups, PREG_OFFSET_CAPTURE);
        $lists = array_map(fn (array $group) => substr($sql, $group[1], strlen($group[0])), $groups[1]);
        $columns = array_map(self::bare(...), explode(',', array_shift($lists)));
        $named = ! array_is_list($bindings);
        $rows = [];

        foreach ($lists as $list) {
            $values = [];

            foreach (self::split($list, self::mask($list, $connection)) as $value) {
                $value = trim($value);

                $values[] = match (true) {
                    $value === '?' && ! $named => array_shift($bindings),
                    $named && preg_match('/^:\w+$/', $value) === 1 => $bindings[substr($value, 1)] ?? $bindings[$value] ?? null,
                    is_numeric($value) => $value,
                    strtolower($value) === 'null' => null,
                    preg_match("/^'[^'\\\\]*'$/", $value) === 1 => substr($value, 1, -1),
                    default => new Expression($value),
                };

                if (end($values) instanceof Expression && ! $named) {
                    $bindings = array_slice($bindings, self::placeholders($value, $connection));
                }
            }

            if (count($values) !== count($columns)) {
                return null;
            }

            $rows[] = array_combine($columns, $values);
        }

        return $rows;
    }

    /**
     * The columns of an insert, as the query builder compiles it.
     *
     * @return list<string>
     */
    public static function insertColumns(string $sql): array
    {
        return preg_match('/^[^(]*\(([^)]*)\)\s*values/i', $sql, $match) ? array_map(self::bare(...), explode(',', $match[1])) : [];
    }

    // PostgreSQL also has E'it\'s' and $$it's$$
    private static function hasOtherQuotes(string $sql, Connection $connection): bool
    {
        return $connection->getDriverName() === 'pgsql' && preg_match("/\be'|\\$\w*\\$/i", $sql);
    }

    // The statement with everything inside quotes and parentheses blanked, at the same positions
    private static function mask(string $sql, Connection $connection): string
    {
        $escapes = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        $quote = null;
        $depth = 0;

        for ($i = 0, $length = strlen($sql); $i < $length; $i++) {
            $char = $sql[$i];
            $blank = $quote !== null || $depth > 0;

            if ($quote !== null) {
                if ($char === '\\' && $escapes && $i + 1 < $length) {
                    $sql[$i++] = "\x01";
                } elseif ($char === $quote) {
                    $quote = null;
                    $blank = $depth > 0;
                }
            } elseif (in_array($char, ["'", '"', '`'], true)) {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                $blank = $depth > 0;
            }

            if ($blank) {
                $sql[$i] = "\x01";
            }
        }

        return $sql;
    }

    /**
     * @return list<string>
     */
    private static function split(string $sql, string $mask): array
    {
        $parts = [];
        $start = 0;

        while (($comma = strpos($mask, ',', $start)) !== false) {
            $parts[] = substr($sql, $start, $comma - $start);
            $start = $comma + 1;
        }

        return [...$parts, substr($sql, $start)];
    }

    // Question marks that are bindings, not text
    private static function placeholders(string $sql, Connection $connection): int
    {
        $escaped = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true) ? "/'(?:[^'\\\\]|\\\\.)*'|\"[^\"]*\"|`[^`]*`/" : "/'[^']*'|\"[^\"]*\"|`[^`]*`/";

        return substr_count(preg_replace($escaped, '', $sql), '?');
    }

    private static function bare(string $name): string
    {
        $name = str_replace(['`', '"', '[', ']'], '', trim($name));

        return substr($name, (int) strrpos('.'.$name, '.'));
    }
}
