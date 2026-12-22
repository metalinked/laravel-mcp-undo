<?php

namespace Metalinked\McpUndo\Check;

use Laravel\Mcp\Server;
use Metalinked\McpUndo\Mcp\Concerns\Undoable;

/**
 * The server that mcp-undo:check talks to, set up like the one of any application.
 */
class CheckServer extends Server
{
    use Undoable;

    protected array $tools = [CheckTool::class];
}
