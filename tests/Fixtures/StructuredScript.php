<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('structured_script')]
class StructuredScript extends Tool
{
    public function handle(): ResponseFactory
    {
        return Response::structured((Script::$run)());
    }
}
