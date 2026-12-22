<?php

namespace Metalinked\McpUndo\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Metalinked\McpUndo\ChangePresenter;
use Metalinked\McpUndo\Facades\McpUndo;

#[Name('mcp_undo_list_changes')]
#[Description('List the latest changes made through this server, newest first, with the values before and after. Use it to check what was done in another conversation, or to find the id of a change to undo with mcp_undo_revert_change.')]
#[IsReadOnly]
class ListChanges extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->description('Defaults to 20, at most 100.')];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(['limit' => ['integer', 'min:1', 'max:100']]);

        $changes = McpUndo::changesFor($request->user(), (int) ($data['limit'] ?? 20));

        return Response::structured(['changes' => $changes->map(ChangePresenter::present(...))->all()]);
    }
}
