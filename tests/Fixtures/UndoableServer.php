<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Laravel\Mcp\Server;
use Metalinked\McpUndo\Mcp\Concerns\Undoable;

class UndoableServer extends Server
{
    use Undoable;

    protected array $tools = [Script::class, StreamingScript::class, PublishPost::class];
}
