<?php

namespace Metalinked\McpUndo\Models;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * The entries as JSON, compressed and encrypted with the application key unless the config
 * says otherwise. It also holds binary values, such as UUIDs stored as bytes.
 *
 * @implements CastsAttributes<list<array<string, mixed>>, list<array<string, mixed>>>
 */
class EntriesCast implements CastsAttributes
{
    private const BINARY = '__binary';

    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        // Plain JSON is a list, so it says by itself that it is not encrypted
        if (! str_starts_with($value, '[')) {
            $value = gzuncompress(Crypt::decryptString($value));
        }

        return $this->decode(json_decode($value, true, flags: JSON_THROW_ON_ERROR));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        $json = json_encode($this->encode($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return config('mcp-undo.encrypt', true) ? Crypt::encryptString(gzcompress($json)) : $json;
    }

    private function encode(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map($this->encode(...), $value),
            is_string($value) && ! mb_check_encoding($value, 'UTF-8') => [self::BINARY => base64_encode($value)],
            default => $value,
        };
    }

    private function decode(mixed $value): mixed
    {
        return match (true) {
            ! is_array($value) => $value,
            array_keys($value) === [self::BINARY] => base64_decode($value[self::BINARY]),
            default => array_map($this->decode(...), $value),
        };
    }
}
