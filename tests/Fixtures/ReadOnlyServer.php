<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

class ReadOnlyServer extends UndoableServer
{
    protected function offersUndo(): bool
    {
        return false;
    }
}
