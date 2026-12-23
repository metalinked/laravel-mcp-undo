<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Illuminate\Contracts\Config\Repository;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Contracts\Transport;
use Metalinked\McpUndo\Mcp\Concerns\Undoable;

class OwnConstructorServer extends Server
{
    use Undoable;

    protected array $tools = [PublishPost::class];

    public function __construct(Transport $transport, protected Repository $settings)
    {
        parent::__construct($transport);
    }
}
