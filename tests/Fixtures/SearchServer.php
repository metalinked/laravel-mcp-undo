<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Metalinked\McpUndo\Mcp\Concerns\Undoable;

class SearchServer extends Server
{
    use Undoable;

    protected array $tools = [ToolSearch::class => [Script::class]];
}
