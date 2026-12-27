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
use Metalinked\McpUndo\Models\Change;

#[Name('mcp_undo_list_changes')]
#[Description('List the latest changes made through this server, newest first, with the values before and after. Use it to check what was done in another conversation, or to find the id of a change to undo with mcp_undo_revert_change. Long values are shortened to the part that changed, and "shortened" gives their real length: pass the id of a change to read them whole. "more_changes" is how many of its rows are not shown.')]
#[IsReadOnly]
class ListChanges extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->description('Defaults to 20, at most 100.'),
            'id' => $schema->integer()->description('Only this change, with its values whole.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(['limit' => ['integer', 'min:1', 'max:100'], 'id' => ['integer']]);

        if (isset($data['id'])) {
            $change = Change::query()->find($data['id']);

            // Same answer for a missing change and someone else's
            return $change && McpUndo::allows($request->user(), $change)
                ? Response::structured(['changes' => [ChangePresenter::present($change, whole: true)]])
                : Response::error("No change with id {$data['id']} was found.");
        }

        $changes = McpUndo::changesFor($request->user(), (int) ($data['limit'] ?? 20));

        return Response::structured(['changes' => ChangePresenter::presentAll($changes)]);
    }
}
