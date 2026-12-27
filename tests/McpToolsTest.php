<?php

namespace Metalinked\McpUndo\Tests;

use Closure;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Metalinked\McpUndo\ChangePresenter;
use Metalinked\McpUndo\Check\CheckTransport;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Mcp\Tools\ListChanges;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Recorder;
use Metalinked\McpUndo\Tests\Fixtures\Customer;
use Metalinked\McpUndo\Tests\Fixtures\OwnConstructorServer;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\PrivateUser;
use Metalinked\McpUndo\Tests\Fixtures\PublishPost;
use Metalinked\McpUndo\Tests\Fixtures\ReadOnlyServer;
use Metalinked\McpUndo\Tests\Fixtures\Script;
use Metalinked\McpUndo\Tests\Fixtures\SearchServer;
use Metalinked\McpUndo\Tests\Fixtures\Server;
use Metalinked\McpUndo\Tests\Fixtures\UndoableServer;
use Metalinked\McpUndo\Tests\Fixtures\User;

class McpToolsTest extends TestCase
{
    public function test_a_tool_records_and_the_agent_undoes_it(): void
    {
        $user = User::create(['name' => 'Ann']);
        $post = Post::create(['title' => 'Hello']);

        Server::actingAs($user)->tool(PublishPost::class, ['id' => $post->id])->assertOk();
        $change = Change::sole();
        $this->assertSame(['publish_post', (string) $user->id], [$change->tool, $change->user_id]);

        Server::actingAs($user)->tool(ListChanges::class)->assertOk()->assertSee('published');
        Server::actingAs($user)->tool(RevertChange::class, ['id' => $change->id])->assertOk();

        $this->assertSame('draft', $post->fresh()->status);
        $this->assertSame('mcp_undo_revert_change', Change::latest('id')->first()->tool);
    }

    public function test_users_only_reach_their_own_changes(): void
    {
        [$ann, $bob] = [User::create(['name' => 'Ann']), User::create(['name' => 'Bob'])];
        $post = Post::create(['title' => 'Hello']);
        Server::actingAs($ann)->tool(PublishPost::class, ['id' => $post->id]);
        $change = Change::sole();

        Server::actingAs($bob)->tool(ListChanges::class)->assertOk()->assertDontSee('publish_post');
        Server::actingAs($bob)->tool(RevertChange::class, ['id' => $change->id])->assertHasErrors(['No change with id']);

        McpUndo::authorizeUsing(fn () => true);

        Server::actingAs($bob)->tool(ListChanges::class)->assertSee('publish_post');
        Server::actingAs($bob)->tool(RevertChange::class, ['id' => $change->id])->assertOk();
    }

    public function test_the_same_id_in_another_table_of_users_is_somebody_else(): void
    {
        [$user, $customer] = [(new User)->forceFill(['id' => 1]), (new Customer)->forceFill(['id' => 1])];
        $post = Post::create(['title' => 'Hello']);
        Server::actingAs($user)->tool(PublishPost::class, ['id' => $post->id]);
        $change = Change::sole();

        $this->assertSame([true, false, false], [$change->isBy($user), $change->isBy($customer), $change->isBy(null)]);
        Server::actingAs($customer)->tool(ListChanges::class)->assertOk()->assertDontSee('publish_post');
        Server::actingAs($customer)->tool(RevertChange::class, ['id' => 1])->assertHasErrors(['No change with id']);

        // Changes from before the table was kept
        DB::table('mcp_undo_changes')->update(['user_type' => null]);
        Server::actingAs($user)->tool(ListChanges::class)->assertSee('publish_post');
        Server::actingAs($user)->tool(RevertChange::class, ['id' => 1])->assertOk();
    }

    public function test_a_long_list_leaves_rows_out_but_no_changes(): void
    {
        DB::table('comments')->insert(array_fill(0, 30, ['post_id' => 1, 'body' => str_repeat('a long body ', 20)]));

        foreach (range(1, 20) as $i) {
            McpUndo::record('t', fn () => DB::table('comments')->update(['body' => str_repeat("body $i ", 30)]));
        }

        $list = ChangePresenter::presentAll(McpUndo::changesFor(null));

        $this->assertLessThan(50_000, strlen(json_encode($list)));
        $this->assertSame(range(20, 1), array_column($list, 'id'));
        $this->assertCount(25, $list[0]['changes']);
        $this->assertSame([5, 30], [$list[0]['more_changes'], $list[19]['more_changes']]);
        $this->assertSame([], $list[19]['changes']);
        Server::tool(ListChanges::class)->assertOk()->assertSee('"more_changes"');
    }

    public function test_the_tools_behind_a_tool_search_are_named(): void
    {
        if (! class_exists(ToolSearch::class)) {
            $this->markTestSkipped('This version of laravel/mcp does not have it.');
        }

        $post = Post::create(['title' => 'Hello']);
        Script::$run = fn () => $post->update(['title' => 'New']);
        (new SearchServer($transport = new CheckTransport))->start();

        $answer = $transport->call('execute_tools', ['calls' => [['name' => 'script', 'arguments' => (object) []]]]);

        $this->assertStringContainsString('Recorded as change #1', $answer['text']);
        $this->assertSame('script', Change::sole()->tool);
    }

    public function test_hidden_columns_are_not_shown_but_are_restored(): void
    {
        $user = User::create(['name' => 'Ann']);
        $post = Post::create(['title' => 'Hello', 'secret' => 'old-secret'])->fresh();
        $change = McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['secret' => 'new-secret']), user: $user);

        Server::actingAs($user)->tool(ListChanges::class)
            ->assertSee('[hidden]')
            ->assertDontSee(['old-secret', 'new-secret']);
        Server::actingAs($user)->tool(RevertChange::class, ['id' => $change->id])
            ->assertOk()
            ->assertDontSee(['old-secret', 'new-secret']);

        $this->assertSame('old-secret', $post->fresh()->secret);
    }

    public function test_hidden_columns_are_not_shown_either_when_the_model_was_not_used(): void
    {
        Relation::morphMap(['user' => PrivateUser::class]);
        User::create(['name' => 'Ann']);

        try {
            McpUndo::record('t', fn () => DB::table('users')->update(['name' => 'Bob']));
            Server::tool(ListChanges::class)->assertSee('[hidden]')->assertDontSee('Ann')->assertDontSee('Bob');
        } finally {
            Relation::morphMap([], false);
        }

        McpUndo::revert(Change::first());
        $this->assertSame('Ann', User::sole()->name);
    }

    public function test_what_a_tool_records_by_hand_is_told_as_it_is(): void
    {
        Log::spy();
        Post::create(['title' => 'Hello']);
        $lost = fn () => DB::table('comments')->insertUsing(['post_id', 'body'], DB::table('posts')->select('id', 'title'));
        $run = function (Closure $write) {
            Script::$run = $write;

            return UndoableServer::tool(Script::class)->assertOk();
        };

        // Nothing that can be recorded
        $run(fn () => $this->assertNull(McpUndo::record('t', $lost)))
            ->assertSee('Some writes to comments were not recorded')->assertDontSee('Recorded as change');
        Log::shouldHaveReceived('warning')->once();

        // A part of it
        $run(fn () => McpUndo::record('t', fn () => Post::find(1)->update(['title' => 'New']) && $lost()))
            ->assertSee('Recorded as change #1.')->assertSee('Some writes to comments were not recorded')->assertDontSee('to undo it');

        // Recorded, and then rolled back by the tool
        $run(function () {
            DB::beginTransaction();
            McpUndo::record('t', fn () => Post::find(1)->update(['title' => 'Newer']));
            DB::rollBack();
        })->assertDontSee('Recorded as change');
    }

    public function test_the_refusal_reaches_the_agent(): void
    {
        $user = User::create(['name' => 'Ann']);
        $post = Post::create(['title' => 'Hello']);
        Server::actingAs($user)->tool(PublishPost::class, ['id' => $post->id]);
        $post->fresh()->update(['status' => 'archived']);

        Server::actingAs($user)->tool(RevertChange::class, ['id' => Change::sole()->id])
            ->assertHasErrors(['edited afterwards']);
    }

    public function test_artisan_commands(): void
    {
        $post = Post::create(['title' => 'Hello'])->fresh();
        $change = McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['title' => 'New']));

        $this->artisan('mcp-undo:list')->assertSuccessful();
        $this->artisan('mcp-undo:revert', ['id' => $change->id])->assertSuccessful();
        $this->artisan('mcp-undo:revert', ['id' => $change->id])->assertFailed();
    }

    public function test_a_server_can_leave_the_undo_out(): void
    {
        $post = Post::create(['title' => 'Hello']);
        Script::$run = fn () => Post::query()->find($post->id)->update(['title' => 'New']);

        ReadOnlyServer::tool(Script::class)->assertOk()->assertSee('Recorded as change #1.')->assertDontSee('to undo it');
        $this->assertSame([], array_values(array_intersect([ListChanges::class, RevertChange::class], $this->toolsOf(ReadOnlyServer::class))));
        $this->assertContains(RevertChange::class, $this->toolsOf(UndoableServer::class));

        McpUndo::revert(1);
        $this->assertSame('Hello', $post->fresh()->title);
    }

    public function test_a_server_with_its_own_constructor_records_too(): void
    {
        $user = User::create(['name' => 'Ann']);
        $post = Post::create(['title' => 'Hello']);

        OwnConstructorServer::actingAs($user)->tool(PublishPost::class, ['id' => $post->id])->assertOk()->assertSee('Recorded as change #1.');
        OwnConstructorServer::actingAs($user)->tool(RevertChange::class, ['id' => 1])->assertOk();
        $this->assertSame('draft', $post->fresh()->status);

        Mcp::web('mcp', OwnConstructorServer::class);
        $this->postJson('mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertOk()->assertSee('mcp_undo_revert_change');
    }

    public function test_the_agent_is_told_the_tool_that_the_server_has(): void
    {
        $post = Post::create(['title' => 'Hello']);
        Script::$run = fn () => Post::query()->find($post->id)->update(['title' => 'New']);

        $server = new class(new CheckTransport) extends ReadOnlyServer
        {
            protected function boot(): void
            {
                $this->tools[] = new #[Name('take_back')] class extends RevertChange {};
            }
        };

        $server::tool(Script::class)->assertOk()->assertSee('Use take_back to undo it.');
    }

    /**
     * @param  class-string<UndoableServer>  $server
     * @return list<mixed>
     */
    private function toolsOf(string $server): array
    {
        $server = new $server(new CheckTransport);
        $server->start();

        return (fn () => $this->tools)->call($server);
    }
}
