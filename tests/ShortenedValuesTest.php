<?php

namespace Metalinked\McpUndo\Tests;

use Metalinked\McpUndo\ChangePresenter;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Mcp\Tools\ListChanges;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\Server;
use Metalinked\McpUndo\Tests\Fixtures\User;

class ShortenedValuesTest extends TestCase
{
    // A JSON column, because it has room for a long text on every database
    private function edit(string $before, string $after): Change
    {
        $post = Post::create(['title' => 'Hello', 'meta' => ['text' => $before]])->fresh();

        return McpUndo::record('t', fn () => $post->update(['meta' => ['text' => $after]]));
    }

    private function shown(Change $change, bool $whole = false): array
    {
        return ChangePresenter::present($change->fresh(), $whole)['changes'][0];
    }

    public function test_a_long_text_shows_the_part_that_changed(): void
    {
        $text = str_repeat('àé ', 1000);
        $entry = $this->shown($this->edit($text.'the end', $text.'the end, and more'));

        foreach (['before' => 'the end"}', 'after' => 'the end, and more"}'] as $side => $end) {
            $value = $entry[$side]['meta'];
            $this->assertStringStartsWith('…', $value);
            $this->assertStringEndsWith($end, $value);
            $this->assertSame(201, mb_strlen($value));
            $this->assertGreaterThan(3000, $entry['shortened'][$side]['meta']);
        }
    }

    public function test_a_change_at_the_beginning_or_in_the_middle_is_shown_too(): void
    {
        $text = str_repeat('word ', 500);

        $entry = $this->shown($this->edit("One $text", "Two $text"));
        $this->assertStringContainsString('One word', $entry['before']['meta']);
        $this->assertStringContainsString('Two word', $entry['after']['meta']);
        $this->assertStringEndsWith('…', $entry['after']['meta']);

        $entry = $this->shown($this->edit("{$text}One $text", "{$text}Two $text"));
        $this->assertStringContainsString('word One word', $entry['before']['meta']);
        $this->assertStringContainsString('word Two word', $entry['after']['meta']);
    }

    public function test_only_the_long_side_is_shortened(): void
    {
        $entry = $this->shown($this->edit('short', str_repeat('word ', 500)));

        $this->assertStringContainsString('short', $entry['before']['meta']);
        $this->assertSame(['after'], array_keys($entry['shortened']));
        $this->assertArrayNotHasKey('shortened', $this->shown($this->edit('short', 'shorter')));
    }

    public function test_what_is_stored_and_undone_is_whole(): void
    {
        $text = str_repeat('word ', 500);
        $change = $this->edit("One $text", "Two $text");
        $this->shown($change);

        $this->assertStringContainsString("Two $text", $change->fresh()->entries[0]['after']['meta']);
        McpUndo::revert($change);
        $this->assertSame("One $text", Post::sole()->meta['text']);
    }

    public function test_the_agent_reads_one_change_whole(): void
    {
        [$ann, $bob] = [User::create(['name' => 'Ann']), User::create(['name' => 'Bob'])];
        $text = str_repeat('word ', 500);
        $post = Post::create(['title' => 'Hello', 'secret' => 'old-secret'])->fresh();
        $change = McpUndo::record('t', fn () => $post->update(['meta' => ['text' => $text], 'secret' => 'new-secret']), user: $ann);
        McpUndo::record('t', fn () => $post->update(['title' => 'Later']), user: $ann);

        Server::actingAs($ann)->tool(ListChanges::class)->assertOk()->assertSee('shortened')->assertDontSee($text);
        Server::actingAs($ann)->tool(ListChanges::class, ['id' => $change->id])
            ->assertOk()
            ->assertSee([$text, '[hidden]'])
            ->assertDontSee(['shortened', 'Later', 'new-secret']);

        Server::actingAs($bob)->tool(ListChanges::class, ['id' => $change->id])->assertHasErrors(["No change with id {$change->id} was found."]);
        Server::actingAs($ann)->tool(ListChanges::class, ['id' => 999])->assertHasErrors(['No change with id 999 was found.']);
    }
}
