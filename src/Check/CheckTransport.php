<?php

namespace Metalinked\McpUndo\Check;

use Closure;
use Laravel\Mcp\Server\Contracts\Transport;

/**
 * Keeps what the server answers.
 */
class CheckTransport implements Transport
{
    /** @var list<string> */
    private array $messages = [];

    private ?Closure $handler = null;

    public function onReceive(Closure $handler): void
    {
        $this->handler = $handler;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{text: string, error: bool}
     */
    public function call(string $tool, array $arguments = []): array
    {
        $this->messages = [];
        ($this->handler)(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]]));

        $answer = $this->answer();
        $texts = array_column($answer['result']['content'] ?? [], 'text');

        return [
            'text' => $texts ? implode(' ', $texts) : (string) ($answer['error']['message'] ?? 'no answer'),
            'error' => ! $texts || ($answer['result']['isError'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        return json_decode(implode('', $this->messages), true) ?? [];
    }

    public function run(): void {}

    public function send(string $message): void
    {
        $this->messages[] = $message;
    }

    public function stream(Closure $stream): void
    {
        $stream();
    }
}
