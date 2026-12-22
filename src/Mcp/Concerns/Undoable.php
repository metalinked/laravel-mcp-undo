<?php

namespace Metalinked\McpUndo\Mcp\Concerns;

use Laravel\Mcp\Server\Contracts\Transport;
use Metalinked\McpUndo\Mcp\RecordingCallTool;
use Metalinked\McpUndo\Mcp\Tools\ListChanges;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;

/**
 * For your MCP server: records what every tool writes to the database, and adds the
 * mcp_undo_list_changes and mcp_undo_revert_change tools.
 */
trait Undoable
{
    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $this->addMethod('tools/call', RecordingCallTool::class);

        foreach ([ListChanges::class, RevertChange::class] as $tool) {
            if (! in_array($tool, $this->tools, true)) {
                $this->tools[] = $tool;
            }
        }
    }
}
