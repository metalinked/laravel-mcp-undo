<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

class PostPolicy
{
    /** @var list<string> */
    public static array $allowed = [];

    public static ?int $only = null;

    public function __call(string $ability, array $arguments): bool
    {
        return in_array($ability, self::$allowed, true) && (self::$only === null || $arguments[0]->id === self::$only);
    }
}
