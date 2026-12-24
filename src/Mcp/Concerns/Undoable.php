<?php

namespace Metalinked\McpUndo\Mcp\Concerns;

use Metalinked\McpUndo\Mcp\DescribingListTools;
use Metalinked\McpUndo\Mcp\RecordingCallTool;
use Metalinked\McpUndo\Mcp\Tools\ListChanges;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;

/**
 * For your MCP server: records what every tool writes to the database, and adds the
 * mcp_undo_list_changes and mcp_undo_revert_change tools.
 */
trait Undoable
{
    // Not in the constructor: a server with its own would replace it, and nothing would be recorded
    public function start(): void
    {
        $this->addMethod('tools/call', RecordingCallTool::class);
        $this->addMethod('tools/list', DescribingListTools::class);

        foreach ($this->offersUndo() ? [ListChanges::class, RevertChange::class] : [] as $tool) {
            if (! in_array($tool, $this->tools, true)) {
                $this->tools[] = $tool;
            }
        }

        parent::start();
    }

    /**
     * Whether the agent gets the two tools. Override it for a server that can be read only.
     * What the tools write is recorded in any case.
     */
    protected function offersUndo(): bool
    {
        return true;
    }
}
