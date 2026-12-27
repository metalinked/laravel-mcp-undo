<?php

namespace Metalinked\McpUndo\Mcp;

use Generator;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\ExecuteTools;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Metalinked\McpUndo\Capture;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;
use Metalinked\McpUndo\McpUndo;
use Metalinked\McpUndo\Models\Change;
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
        $tool = $this->toolName($request, $context);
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

    /**
     * With the tool search of laravel/mcp, the agent calls one tool that runs the others.
     */
    private function toolName(JsonRpcRequest $request, ServerContext $context): string
    {
        $name = (string) ($request->params['name'] ?? '');
        $calls = $request->params['arguments']['calls'] ?? null;

        if (! is_array($calls) || ! $context->tools()->first(fn (Tool $tool) => $tool instanceof ExecuteTools && $tool->name() === $name)) {
            return $name;
        }

        $names = array_unique(array_filter(array_column($calls, 'name'), is_string(...)));

        return $names ? Str::limit(implode(', ', $names), 250) : $name;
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
            ['entries' => $entries, 'noted' => $noted, 'unrecorded' => $unrecorded] = $capture->stop();
            app(McpUndo::class)->warn("the tool {$tool}", $unrecorded);
            $own = $entries ? app(McpUndo::class)->logEntries($entries, $tool, $unrecorded)->id : null;

            // The tool may have rolled back what it recorded by hand
            $ids = array_filter(array_column($noted, 'id'));
            $kept = $ids ? Change::query()->useWritePdo()->whereKey($ids)->pluck('id')->all() : [];

            foreach ($noted as $note) {
                if ($note['id'] === null || in_array($note['id'], $kept, true)) {
                    $unrecorded += $note['unrecorded'];
                }
            }

            $changes = [...$kept, ...($own ? [$own] : [])];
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
