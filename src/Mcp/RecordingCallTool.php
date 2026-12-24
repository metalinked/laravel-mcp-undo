<?php

namespace Metalinked\McpUndo\Mcp;

use Generator;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Metalinked\McpUndo\Capture;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;
use Metalinked\McpUndo\McpUndo;
use Throwable;

/**
 * The tools/call method, recording what the tool writes and telling the agent the change id.
 */
class RecordingCallTool extends CallTool
{
    // Where the note goes in the structured content
    public const KEY = 'mcp_undo';

    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $capture = app(Capture::class);
        $tool = (string) ($request->params['name'] ?? '');
        $capture->start();

        try {
            $response = parent::handle($request, $context);
        } catch (Throwable $e) {
            // Whatever was written before the failure is still there
            $this->finish($capture, $tool, $context);

            throw $e;
        }

        if ($response instanceof Generator) {
            return $this->stream($capture, $tool, $response, $context);
        }

        return $this->annotate($response, $this->finish($capture, $tool, $context));
    }

    private function stream(Capture $capture, string $tool, Generator $messages, ServerContext $context): Generator
    {
        try {
            foreach ($messages as $message) {
                yield isset($message->content['result']) ? $this->annotate($message, $this->finish($capture, $tool, $context)) : $message;
            }
        } finally {
            if ($capture->isActive()) {
                $this->finish($capture, $tool, $context);
            }
        }
    }

    // Returns what to tell the agent, or null when there was nothing to record
    private function finish(Capture $capture, string $tool, ServerContext $context): ?string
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
            $undo = $unrecorded ? null : $context->tools()->first(fn (Tool $tool) => $tool instanceof RevertChange);
            $notes[] = "Recorded as change $ids.".($undo ? " Use {$undo->name()} to undo it." : '');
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

            // Some clients give the agent only this when a tool has it
            if (is_array($structured = $result['structuredContent'] ?? null) && ! array_is_list($structured)) {
                $result['structuredContent'] = $structured + [self::KEY => $note];
            }

            $response->content['result'] = $result;
        }

        return $response;
    }
}
