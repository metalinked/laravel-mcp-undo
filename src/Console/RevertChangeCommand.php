<?php

namespace Metalinked\McpUndo\Console;

use Illuminate\Console\Command;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;

class RevertChangeCommand extends Command
{
    protected $signature = 'mcp-undo:revert {id : Change id, from mcp-undo:list}';

    protected $description = 'Undo a logged change';

    public function handle(): int
    {
        $id = (int) $this->argument('id');

        try {
            $undo = McpUndo::revert($id, 'artisan');
        } catch (CannotRevert $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Change #{$id} undone (logged as #{$undo->id}).");

        return self::SUCCESS;
    }
}
