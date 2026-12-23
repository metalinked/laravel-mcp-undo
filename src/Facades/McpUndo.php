<?php

namespace Metalinked\McpUndo\Facades;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Metalinked\McpUndo\Models\Change;

/**
 * @method static Change|null record(string $tool, Closure $callback, ?string $summary = null, ?Model $subject = null, ?Authenticatable $user = null, ?string $client = null)
 * @method static Change revert(Change|int $change, string $tool = 'manual', ?Authenticatable $user = null, ?string $client = null, bool $authorize = false)
 * @method static bool isReverting()
 * @method static \Illuminate\Support\Collection<int, Change> changesFor(?Authenticatable $user, int $limit = 20)
 * @method static bool allows(?Authenticatable $user, Change $change)
 * @method static void authorizeUsing(Closure $callback)
 * @method static void blockRevertUsing(Closure $callback)
 * @method static void afterReverting(Closure $callback)
 * @method static void resolveClientUsing(Closure $callback)
 *
 * @see \Metalinked\McpUndo\McpUndo
 */
class McpUndo extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Metalinked\McpUndo\McpUndo::class;
    }
}
