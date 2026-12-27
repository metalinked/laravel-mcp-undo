<?php

namespace Metalinked\McpUndo\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Metalinked\McpUndo\ChangePresenter;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;

#[Name('mcp_undo_revert_change')]
#[Description('Undo a change made through this server (an id from mcp_undo_list_changes): the records go back to how they were before. It refuses if they were edited since, and says which changes to undo first when those edits were made here too. Ask the user before undoing, also those.')]
#[IsDestructive]
class RevertChange extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('Change id, from mcp_undo_list_changes.')->required()];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(['id' => ['required', 'integer']]);
        $change = Change::query()->find($data['id']);

        // Same answer for a missing change and someone else's
        if (! $change || ! McpUndo::allows($request->user(), $change)) {
            return Response::error("No change with id {$data['id']} was found.");
        }

        try {
            $undo = McpUndo::revert($change, $this->name(), $request->user(), authorize: true);
        } catch (CannotRevert $e) {
            return Response::error($e->getMessage());
        }

        return Response::structured(['undo' => ChangePresenter::presentAll([$undo])[0]]);
    }
}
