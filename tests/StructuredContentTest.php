<?php

namespace Metalinked\McpUndo\Tests;

use Closure;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Facades\Mcp;
use Metalinked\McpUndo\Check\CheckTransport;
use Metalinked\McpUndo\Tests\Fixtures\ClosedSchemaScript;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\Script;
use Metalinked\McpUndo\Tests\Fixtures\StructuredScript;
use Metalinked\McpUndo\Tests\Fixtures\UndoableServer;

/**
 * Some clients give the agent only the structured content of a result, when it has it.
 */
class StructuredContentTest extends TestCase
{
    private const NOTE = 'Recorded as change #1. Use mcp_undo_revert_change to undo it.';

    protected function setUp(): void
    {
        parent::setUp();

        $server = new class(new CheckTransport) extends UndoableServer
        {
            protected array $tools = [Script::class, StructuredScript::class, ClosedSchemaScript::class];
        };
        Mcp::web('mcp', $server::class);
        Post::create(['title' => 'Hello']);
    }

    private function rpc(string $method, array $params = []): array
    {
        return $this->postJson('mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params])->assertOk()->json('result');
    }

    private function runTool(string $tool, Closure $write): array
    {
        Script::$run = $write;

        return $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) []]);
    }

    public function test_the_change_number_is_in_the_structured_content_too(): void
    {
        $result = $this->runTool('structured_script', function () {
            Post::sole()->update(['title' => 'New']);

            return ['saved' => true];
        });

        $this->assertSame(['saved' => true, 'mcp_undo' => self::NOTE], $result['structuredContent']);
        $this->assertSame(self::NOTE, end($result['content'])['text']);
    }

    public function test_so_is_the_warning_that_something_was_not_recorded(): void
    {
        $result = $this->runTool('structured_script', function () {
            DB::table('comments')->insertUsing(['post_id', 'body'], DB::table('posts')->select('id', 'title'));

            return ['saved' => true];
        });

        $this->assertStringContainsString('comments were not recorded', $result['structuredContent']['mcp_undo']);
    }

    public function test_results_with_nothing_to_tell_stay_as_they_are(): void
    {
        $result = $this->runTool('structured_script', fn () => ['saved' => false]);
        $this->assertSame(['saved' => false], $result['structuredContent']);

        $result = $this->runTool('script', fn () => Post::sole()->update(['title' => 'New']));
        $this->assertArrayNotHasKey('structuredContent', $result);
    }

    public function test_the_application_keeps_its_own_key_and_its_lists(): void
    {
        $write = fn (array $answer) => function () use ($answer) {
            Post::sole()->update(['title' => uniqid()]);

            return $answer;
        };

        $this->assertSame(['mcp_undo' => 'mine'], $this->runTool('structured_script', $write(['mcp_undo' => 'mine']))['structuredContent']);
        $this->assertSame(['a', 'b'], $this->runTool('structured_script', $write(['a', 'b']))['structuredContent']);
    }

    public function test_the_result_matches_the_output_schema_of_the_tool(): void
    {
        $schemas = array_column($this->rpc('tools/list')['tools'], 'outputSchema', 'name');
        $this->assertSame(['closed_schema_script'], array_keys($schemas));
        $schema = $schemas['closed_schema_script'];

        $result = $this->runTool('closed_schema_script', function () {
            Post::sole()->update(['title' => 'New']);

            return ['saved' => true];
        });

        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['saved'], $schema['required']);
        $this->assertSame('string', $schema['properties']['mcp_undo']['type']);
        $this->assertSame([], array_diff_key($result['structuredContent'], $schema['properties']));
        $this->assertSame(self::NOTE, $result['structuredContent']['mcp_undo']);
    }
}
