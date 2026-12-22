<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Metalinked\McpUndo\Mcp\Tools\ListChanges;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;

class Server extends \Laravel\Mcp\Server
{
    protected array $tools = [PublishPost::class, ListChanges::class, RevertChange::class];
}
