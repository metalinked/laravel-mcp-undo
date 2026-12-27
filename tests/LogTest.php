<?php

namespace Metalinked\McpUndo\Tests;

use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Mcp\Tools\ListChanges;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tests\Fixtures\Comment;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\Script;
use Metalinked\McpUndo\Tests\Fixtures\UndoableServer;

class LogTest extends TestCase
{
    private function runTool(Closure $write): mixed
    {
        Script::$run = $write;

        return UndoableServer::tool(Script::class);
    }

    private function change(string $title = 'New'): Change
    {
        $post = Post::firstOrCreate(['id' => 1], ['title' => 'Hello']);

        return McpUndo::record('t', fn () => $post->update(['title' => $title]));
    }

    private function stored(): string
    {
        return DB::table('mcp_undo_changes')->value('entries');
    }

    public function test_the_values_are_encrypted(): void
    {
        $change = $this->change('Private words');

        $this->assertStringNotContainsString('Private words', $this->stored());
        $this->assertStringNotContainsString('title', $this->stored());
        $this->assertSame('Private words', $change->fresh()->entries[0]['after']['title']);

        McpUndo::revert($change);
        $this->assertSame('Hello', Post::sole()->title);
    }

    public function test_encryption_can_be_turned_off_and_on_with_changes_already_logged(): void
    {
        config(['mcp-undo.encrypt' => false]);
        $plain = $this->change('One');
        $this->assertStringContainsString('"title":"One"', $this->stored());

        config(['mcp-undo.encrypt' => true]);
        $encrypted = $this->change('Two');
        config(['mcp-undo.encrypt' => false]);

        McpUndo::revert($encrypted);
        McpUndo::revert($plain);
        $this->assertSame('Hello', Post::sole()->title);
    }

    public function test_a_lost_application_key_is_explained(): void
    {
        $change = $this->change();
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);

        UndoableServer::tool(ListChanges::class)->assertOk()->assertSee('another application key');

        $this->expectException(CannotRevert::class);
        $this->expectExceptionMessage('another application key');
        McpUndo::revert($change->id);
    }

    public function test_the_command_deletes_old_changes_only(): void
    {
        array_map($this->change(...), ['A', 'B', 'C']);
        DB::table('mcp_undo_changes')->where('id', 1)->update(['created_at' => now()->subDays(31)]);
        DB::table('mcp_undo_changes')->where('id', 2)->update(['created_at' => now()->subDays(29)]);

        $this->artisan('mcp-undo:prune')->assertSuccessful();
        $this->assertSame([2, 3], Change::orderBy('id')->pluck('id')->all());

        $this->artisan('mcp-undo:prune', ['--days' => 7])->assertSuccessful();
        $this->assertSame([3], Change::orderBy('id')->pluck('id')->all());

        $this->artisan('mcp-undo:prune', ['--days' => 0])->assertFailed();
        $this->artisan('mcp-undo:prune', ['--days' => 'all'])->assertFailed();
        $this->assertSame(1, Change::count());
    }

    public function test_old_changes_go_without_the_scheduler_too(): void
    {
        $this->change('A');
        DB::table('mcp_undo_changes')->update(['created_at' => now()->subDays(31)]);

        $this->runTool(fn () => Post::find(1)->update(['title' => 'B']))->assertSee('Recorded as change #2');

        $this->assertSame([2], Change::orderBy('id')->pluck('id')->all());
    }

    public function test_nothing_is_cleaned_inside_a_transaction_of_the_application(): void
    {
        $this->change('A');
        DB::table('mcp_undo_changes')->update(['created_at' => now()->subDays(31)]);

        // A deadlock there would undo what the application wrote, without it knowing
        DB::transaction(fn () => $this->change('B'));
        $this->assertSame(2, Change::count());

        $this->change('C');
        $this->assertSame([2, 3], Change::orderBy('id')->pluck('id')->all());
    }

    public function test_the_days_can_be_changed_or_turned_off(): void
    {
        $this->change('A');
        DB::table('mcp_undo_changes')->update(['created_at' => now()->subYears(2)]);

        config(['mcp-undo.keep_days' => null]);
        $this->change('B');
        $this->artisan('mcp-undo:prune')->assertSuccessful();
        $this->assertSame(2, Change::count());

        config(['mcp-undo.keep_days' => 800]);
        $this->change('C');
        $this->assertSame(3, Change::count());

        config(['mcp-undo.keep_days' => 90]);
        $this->change('D');
        $this->assertSame(3, Change::count());
    }

    public function test_the_cleaning_is_scheduled_every_day(): void
    {
        $commands = array_map(fn ($event) => $event->expression.' '.$event->command, $this->app->make(Schedule::class)->events());

        $this->assertCount(1, preg_grep('/^0 0 \* \* \* .*mcp-undo:prune/', $commands));
    }

    public function test_a_call_that_writes_too_much_is_not_held_in_memory(): void
    {
        config(['mcp-undo.max_rows_per_call' => 5]);
        Post::create(['title' => 'Hello']);

        $this->runTool(function () {
            for ($i = 0; $i < 8; $i++) {
                Comment::create(['post_id' => 1, 'body' => "c$i"]);
            }
        })->assertOk()->assertSee('Some writes to comments were not recorded')->assertDontSee('Recorded as change');

        $this->assertSame([8, 0], [Comment::count(), Change::count()]);
    }

    public function test_an_undo_whose_listeners_cannot_be_taken_back_is_refused(): void
    {
        $change = $this->change();
        Post::updated(function () {
            DB::table('comments')->insertUsing(['post_id', 'body'], DB::table('posts')->select('id', 'title'));
        });

        try {
            McpUndo::revert($change);
            $this->fail('The revert was not refused.');
        } catch (CannotRevert $e) {
            $this->assertStringContainsString('cannot be taken back', $e->getMessage());
        }

        $this->assertSame(['New', 0], [Post::sole()->title, Comment::count()]);
    }
}
