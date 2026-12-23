<?php

namespace Metalinked\McpUndo\Tests;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Facades\Mcp;
use Metalinked\McpUndo\Capture;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tests\Fixtures\Activity;
use Metalinked\McpUndo\Tests\Fixtures\Keyless;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\PublishPost;
use Metalinked\McpUndo\Tests\Fixtures\Script;
use Metalinked\McpUndo\Tests\Fixtures\StreamingScript;
use Metalinked\McpUndo\Tests\Fixtures\Tag;
use Metalinked\McpUndo\Tests\Fixtures\UndoableServer;
use Metalinked\McpUndo\Tracker;
use PDOException;
use ReflectionProperty;
use RuntimeException;
use WeakReference;

class CaptureTest extends TestCase
{
    private function runTool(Closure $run, string $tool = Script::class): mixed
    {
        Script::$run = $run;

        return UndoableServer::tool($tool);
    }

    private function makePost(array $attributes = []): Post
    {
        return Post::create(['title' => 'Hello', ...$attributes])->fresh();
    }

    public function test_a_plain_tool_is_recorded_and_can_be_undone(): void
    {
        $post = $this->makePost(['status' => 'draft']);
        $gone = $this->makePost(['title' => 'Old']);

        $this->runTool(function () use ($post, $gone) {
            Post::find($post->id)->update(['title' => 'New', 'meta' => ['a' => 1]]);
            Post::find($gone->id)->delete();
            Post::create(['title' => 'Extra']);
        })->assertOk()->assertSee('Recorded as change #1');

        $change = Change::sole();
        $this->assertSame(['script', 'update', 3], [$change->tool, $change->action, count($change->entries)]);

        UndoableServer::tool(RevertChange::class, ['id' => $change->id])->assertOk()->assertDontSee('Recorded as');

        $this->assertSame(['Hello', null], [$post->fresh()->title, $post->fresh()->meta]);
        $this->assertNull($gone->fresh()->deleted_at);
        $this->assertSame(2, Post::count());
        $this->assertSame(2, Change::count());
    }

    public function test_listeners_that_return_a_value_do_not_hide_writes(): void
    {
        $post = $this->makePost();
        Post::updating(fn (Post $p) => $p->status = 'edited');
        Post::deleting(fn () => true);

        $this->runTool(fn () => Post::find($post->id)->update(['title' => 'New']));
        McpUndo::revert(Change::sole());

        $this->assertSame('Hello', $post->fresh()->title);
    }

    public function test_rows_written_by_listeners_are_undone_in_the_right_order(): void
    {
        $tag = Tag::create(['name' => 'auto']);
        Post::created(function (Post $p) use ($tag) {
            $p->tags()->attach($tag->id);
        });

        $this->runTool(fn () => Post::create(['title' => 'New']))->assertDontSee('not recorded');
        McpUndo::revert(Change::sole());

        $this->assertSame(0, Post::count());
        $this->assertSame(0, DB::table('post_tag')->count());
    }

    public function test_relations_are_recorded_without_declaring_anything(): void
    {
        $post = $this->makePost();
        [$a, $b] = [Tag::create(['name' => 'a']), Tag::create(['name' => 'b'])];
        $post->tags()->attach($a->id, ['position' => 4]);

        $this->runTool(fn () => Post::find($post->id)->tags()->sync([$b->id]))->assertDontSee('not recorded');
        McpUndo::revert(Change::sole());

        $this->assertSame(['a'], $post->tags()->pluck('name')->all());
        $this->assertEquals(4, $post->tags()->sole()->pivot->position);
    }

    public function test_pivot_rows_removed_by_a_cascade_come_back(): void
    {
        $post = $this->makePost();
        $tag = Tag::create(['name' => 'a']);
        $post->tags()->attach($tag->id, ['position' => 2]);

        $this->runTool(fn () => Post::find($post->id)->forceDelete());
        $this->assertSame(0, DB::table('post_tag')->count());
        McpUndo::revert(Change::sole());

        $this->assertEquals(2, Post::sole()->tags()->sole()->pivot->position);
    }

    public function test_what_cannot_be_recorded_is_reported_and_never_half_undone(): void
    {
        $post = $this->makePost();

        $this->runTool(function () use ($post) {
            Post::find($post->id)->update(['title' => 'New']);
            DB::table('comments')->insertUsing(['post_id', 'body'], DB::table('posts')->select('id', 'title'));
        })->assertOk()->assertSee('Some writes to comments were not recorded');

        try {
            McpUndo::revert(Change::sole());
            $this->fail('The revert was not refused.');
        } catch (CannotRevert $e) {
            $this->assertStringContainsString('half undone', $e->getMessage());
        }

        $this->assertSame('New', $post->fresh()->title);
    }

    /**
     * Fail once with a deadlock, the next time the package reads something by itself.
     */
    private function deadlockTheNextReading(): void
    {
        $done = false;

        DB::connection()->beforeExecuting(function (string $sql) use (&$done) {
            if (! $done && in_array(Tracker::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
                $done = true;

                throw new QueryException('testing', $sql, [], new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock'));
            }
        });
    }

    public function test_a_deadlock_while_recording_reaches_the_application(): void
    {
        [$a, $b] = [$this->makePost(), $this->makePost()];
        $tries = 0;

        $this->runTool(function () use ($a, $b, &$tries) {
            DB::transaction(function () use ($a, $b, &$tries) {
                $tries++;
                Post::whereKey($a->id)->increment('views');
                $tries === 1 && $this->deadlockTheNextReading();
                Post::whereKey($b->id)->increment('views');
            }, 2);
        })->assertSee('Recorded as change')->assertDontSee('not recorded');

        // Swallowed, the second half alone would have been saved
        $this->assertEquals([2, 1, 1], [$tries, $a->fresh()->views, $b->fresh()->views]);
    }

    public function test_a_failure_while_recording_does_not_stop_the_tool(): void
    {
        $post = $this->makePost();
        $this->deadlockTheNextReading();

        $this->runTool(fn () => Post::whereKey($post->id)->update(['title' => 'New']))->assertOk()->assertSee('not recorded');

        $this->assertSame('New', $post->fresh()->title);
    }

    public function test_a_transaction_tried_again_starts_from_what_others_left(): void
    {
        $post = $this->makePost(['views' => 100]);
        $tries = 0;

        $this->runTool(function () use ($post, &$tries) {
            while ($tries < 2) {
                DB::beginTransaction();
                Post::whereKey($post->id)->decrement('views', 3);

                if (++$tries === 1) {
                    DB::rollBack();
                    $this->bySomebodyElse(fn () => Post::whereKey($post->id)->increment('views', 5));
                } else {
                    DB::commit();
                }
            }
        });
        McpUndo::revert(Change::sole());

        $this->assertEquals(105, $post->fresh()->views);
    }

    public function test_an_edit_by_somebody_else_during_the_call_is_not_taken_as_its_own(): void
    {
        $post = $this->makePost(['views' => 100]);

        // Between two writes of the tool
        $this->runTool(function () use ($post) {
            Post::whereKey($post->id)->increment('views');
            $this->bySomebodyElse(fn () => Post::whereKey($post->id)->update(['views' => 500]));
            Post::whereKey($post->id)->increment('views');
        });
        McpUndo::revert(Change::sole());
        $this->assertEquals(500, $post->fresh()->views);

        // After the last one
        $this->runTool(function () use ($post) {
            Post::whereKey($post->id)->update(['title' => 'By the agent']);
            $this->bySomebodyElse(fn () => Post::whereKey($post->id)->update(['title' => 'By a person']));
        });
        $this->expectException(CannotRevert::class);
        McpUndo::revert(Change::latest('id')->first());
    }

    // A worker or an Octane server would pile them up until the database refuses more
    public function test_a_closed_connection_is_let_go(): void
    {
        config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

        $this->runTool(function () {
            DB::connection('other')->statement('create table things (id integer primary key, name text)');
            DB::connection('other')->table('things')->insert(['name' => 'x']);
            DB::connection('other')->table('things')->update(['name' => 'y']);
        });

        $connection = WeakReference::create(DB::connection('other'));
        Script::$run = null;
        DB::purge('other');
        gc_collect_cycles();

        $this->assertNull($connection->get());
    }

    private function bySomebodyElse(Closure $write): void
    {
        app(Capture::class)->suspend($write);
    }

    public function test_a_change_to_the_schema_is_reported(): void
    {
        $this->runTool(fn () => Schema::table('comments', fn (Blueprint $table) => $table->string('extra')->nullable()))
            ->assertSee('not recorded');
    }

    public function test_a_statement_over_the_limit_is_reported(): void
    {
        config(['mcp-undo.max_rows' => 2]);
        array_map(fn () => $this->makePost(), range(1, 3));

        $this->runTool(fn () => Post::query()->update(['title' => 'New']))->assertSee('Some writes to posts were not recorded');
        $this->runTool(fn () => Post::query()->take(2)->orderBy('id')->update(['title' => 'Newer']))->assertSee('Recorded as change');
    }

    public function test_writes_that_leave_nothing_behind_are_not_logged(): void
    {
        $post = $this->makePost();

        $this->runTool(function () use ($post) {
            try {
                DB::transaction(function () use ($post) {
                    Post::find($post->id)->update(['title' => 'Rolled back']);
                    Post::create(['title' => 'Rolled back too']);

                    throw new RuntimeException('boom');
                });
            } catch (RuntimeException) {
            }

            Post::create(['title' => 'Short lived'])->forceDelete();
            Post::find($post->id)->touch();
        })->assertOk()->assertDontSee(['Recorded as', 'not recorded']);

        $this->assertSame(0, Change::count());
    }

    public function test_writes_before_an_exception_are_logged(): void
    {
        $post = $this->makePost();

        $this->runTool(function () use ($post) {
            Post::find($post->id)->update(['title' => 'New']);

            throw new RuntimeException('boom');
        })->assertSee('Recorded as change');

        McpUndo::revert(Change::sole());
        $this->assertSame('Hello', $post->fresh()->title);
    }

    public function test_a_streaming_tool_is_recorded(): void
    {
        $post = $this->makePost();

        $this->runTool(fn () => Post::find($post->id)->update(['title' => 'New']), StreamingScript::class)
            ->assertSee('Recorded as change');

        $this->assertSame('streaming_script', Change::sole()->tool);
    }

    public function test_a_tool_that_records_by_hand_gets_a_single_change(): void
    {
        $post = $this->makePost();

        UndoableServer::tool(PublishPost::class, ['id' => $post->id])->assertSee('Recorded as change #1.');

        $this->assertSame(1, Change::count());
    }

    public function test_a_model_without_a_primary_key_still_saves(): void
    {
        $post = $this->makePost();
        $tag = Tag::create(['name' => 'a']);

        $this->runTool(fn () => Keyless::create(['post_id' => $post->id, 'tag_id' => $tag->id]))
            ->assertOk()
            ->assertSee('Recorded as change');
        McpUndo::revert(Change::sole());

        $this->assertSame(0, DB::table('post_tag')->count());
    }

    public function test_activity_logs_are_neither_recorded_nor_in_the_way(): void
    {
        Post::created(function (Post $p) {
            $p->activities()->create();
        });

        $this->runTool(fn () => Post::create(['title' => 'New']))->assertDontSee('not recorded');
        McpUndo::revert(Change::sole());

        $this->assertSame([0, 1], [Post::count(), Activity::count()]);
    }

    // Whatever the application has in its config, published with an older version or not
    public function test_the_tables_of_the_application_are_ignored_on_top_of_the_usual_ones(): void
    {
        config(['mcp-undo.ignore_tables' => ['notes']]);

        $this->runTool(function () {
            DB::table('notes')->insert(['body' => 'mine']);
            DB::table('activity_log')->insert(['subject_type' => 'post', 'subject_id' => 1]);
        })->assertOk()->assertDontSee('ecorded');

        $this->assertSame(0, Change::count());
    }

    public function test_a_table_with_the_name_of_an_ignored_one_can_be_recorded(): void
    {
        config(['mcp-undo.record_tables' => ['activity_log', 'mcp_undo_changes']]);

        $this->runTool(fn () => DB::table('activity_log')->insert(['subject_type' => 'post', 'subject_id' => 1]))->assertSee('Recorded as change');
        McpUndo::revert(Change::sole());

        $this->assertSame([0, 2], [DB::table('activity_log')->count(), Change::count()]);
    }

    public function test_listeners_do_not_pile_up_with_a_new_instance_per_request(): void
    {
        $count = fn () => [
            count(Event::getRawListeners()[QueryExecuted::class]),
            count((new ReflectionProperty(Connection::class, 'beforeExecutingCallbacks'))->getValue(DB::connection())),
        ];
        $this->runTool(fn () => null);
        $before = $count();

        for ($i = 0; $i < 3; $i++) {
            $this->app->forgetInstance(Capture::class);
            $this->runTool(fn () => Post::create(['title' => 'New']))->assertSee('Recorded as change');
        }

        $this->assertSame($before, $count());
    }

    public function test_it_works_over_the_real_http_transport(): void
    {
        Mcp::web('/mcp', UndoableServer::class);
        $post = $this->makePost();
        Script::$run = fn () => Post::find($post->id)->update(['title' => 'New']);

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'script', 'arguments' => (object) []]])
            ->assertOk()
            ->assertSee('Recorded as change #1');

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])
            ->assertSee(['mcp_undo_list_changes', 'mcp_undo_revert_change']);
    }

    public function test_eloquent_events_are_left_as_they_were(): void
    {
        $dispatcher = Model::getEventDispatcher();

        $this->runTool(fn () => null);

        $this->assertSame($dispatcher, Model::getEventDispatcher());
        $this->makePost()->update(['title' => 'Outside a tool']);
        $this->assertSame(0, Change::count());
    }
}
