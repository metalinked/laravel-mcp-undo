<?php

namespace Metalinked\McpUndo\Mcp\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Request;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Recorder;

/**
 * For your own MCP tools.
 */
trait RecordsChanges
{
    /**
     * @param  Closure(Recorder): mixed  $callback
     */
    protected function recordChanges(Request $request, Closure $callback, ?string $summary = null, ?Model $subject = null): ?Change
    {
        return McpUndo::record($this->name(), $callback, $summary, $subject, $request->user());
    }
}
