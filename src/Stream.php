<?php

namespace Metalinked\McpUndo;

use Closure;
use RuntimeException;

/**
 * Binary data that travels as a stream. A stream is read once, so the ones that belong to the
 * application go back to where they were for its own statement.
 */
final class Stream
{
    /**
     * @return resource
     */
    public static function of(string $contents)
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }

    /**
     * What is left to read. A stream that cannot go back is returned as it is.
     */
    public static function contents(mixed $value): mixed
    {
        if (! is_resource($value) || ! stream_get_meta_data($value)['seekable']) {
            return $value;
        }

        $position = ftell($value);
        $contents = stream_get_contents($value);
        fseek($value, $position);

        return $contents;
    }

    /**
     * Run a query with bindings of the application, and leave its streams untouched.
     *
     * @template T
     *
     * @param  Closure(): T  $query
     * @return T
     */
    public static function borrow(array $bindings, Closure $query): mixed
    {
        $streams = array_filter($bindings, is_resource(...));

        foreach ($streams as $stream) {
            if (! stream_get_meta_data($stream)['seekable']) {
                throw new RuntimeException('The query has a stream that can be read only once.');
            }
        }

        $positions = array_map(ftell(...), $streams);

        try {
            return $query();
        } finally {
            foreach ($streams as $i => $stream) {
                fseek($stream, $positions[$i]);
            }
        }
    }
}
