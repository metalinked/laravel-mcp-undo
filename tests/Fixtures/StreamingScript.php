<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Generator;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('streaming_script')]
class StreamingScript extends Tool
{
    public function handle(): Generator
    {
        yield Response::notification('notifications/message', ['level' => 'info']);

        (Script::$run)();

        yield Response::text('ok');
    }
}
