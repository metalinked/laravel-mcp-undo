<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Closure;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

// A tool that knows nothing about this package: it runs whatever the test gives it
#[Name('script')]
class Script extends Tool
{
    public static ?Closure $run = null;

    public function handle(): Response
    {
        (self::$run)();

        return Response::text('ok');
    }
}
