<?php

namespace Metalinked\McpUndo\Mcp;

use Generator;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Metalinked\McpUndo\Capture;
use Metalinked\McpUndo\McpUndo;
use Throwable;

/**
 * The tools/call method, recording what the tool writes and telling the agent the change id.
 */
class RecordingCallTool extends CallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $capture = app(Capture::class);
        $tool = (string) ($request->params['name'] ?? '');
        $capture->start();

        try {
            $response = parent::handle($request, $context);
        } catch (Throwable $e) {
            // Whatever was written before the failure is still there
            $this->finish($capture, $tool);

            throw $e;
        }

        if ($response instanceof Generator) {
            return $this->stream($capture, $tool, $response);
        }

        return $this->annotate($response, $this->finish($capture, $tool));
    }

    private function stream(Capture $capture, string $tool, Generator $messages): Generator
    {
        try {
            foreach ($messages as $message) {
                yield isset($message->content['result']) ? $this->annotate($message, $this->finish($capture, $tool)) : $message;
            }
        } finally {
            if ($capture->isActive()) {
                $this->finish($capture, $tool);
            }
        }
    }

    // Returns what to tell the agent, or null when there was nothing to record
    private function finish(Capture $capture, string $tool): ?string
    {
        $notes = $changes = $unrecorded = [];

        try {
            ['entries' => $entries, 'changes' => $changes, 'unrecorded' => $unrecorded] = $capture->stop();

            if ($entries) {
                $changes[] = app(McpUndo::class)->logEntries($entries, $tool, $unrecorded)->id;
            }
        } catch (Throwable $e) {
            report($e);
            $notes[] = 'These writes could not be recorded, so they cannot be undone.';
        }

        if ($changes) {
            $ids = implode(', ', array_map(fn (int $id) => "#$id", $changes));
            $notes[] = "Recorded as change $ids.".($unrecorded ? '' : ' Use mcp_undo_revert_change to undo it.');
        }

        if ($unrecorded) {
            $tables = implode(', ', array_keys($unrecorded));
            Log::warning("mcp-undo: the tool {$tool} wrote to {$tables} without it being recorded.");
            $notes[] = "Some writes to {$tables} were not recorded, so this cannot be undone.";
        }

        return $notes ? implode(' ', $notes) : null;
    }

    private function annotate(JsonRpcResponse $response, ?string $note): JsonRpcResponse
    {
        if ($note !== null && isset($response->content['result'])) {
            $result = (array) $response->content['result'];
            $result['content'][] = ['type' => 'text', 'text' => $note];
            $response->content['result'] = $result;
        }

        return $response;
    }
}
