<?php

namespace Metalinked\McpUndo\Mcp;

use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * The tools/list method. Tools that declare an output schema get the key that
 * RecordingCallTool adds, so that their results still match it.
 */
class DescribingListTools extends ListTools
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $response = parent::handle($request, $context);

        foreach ($response->content['result']['tools'] ?? [] as $i => $tool) {
            $tool = is_array($tool) ? $tool : $tool->toArray();

            if (isset($tool['outputSchema'])) {
                $tool['outputSchema']['properties'] = (array) ($tool['outputSchema']['properties'] ?? []) + [
                    RecordingCallTool::KEY => ['type' => 'string', 'description' => 'What was recorded of the changes that the tool made, and how to undo them.'],
                ];
                $response->content['result']['tools'][$i] = $tool;
            }
        }

        return $response;
    }
}
