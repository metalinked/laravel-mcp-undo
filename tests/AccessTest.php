<?php

namespace Metalinked\McpUndo\Tests;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tests\Fixtures\Comment;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\PostPolicy;
use Metalinked\McpUndo\Tests\Fixtures\Script;
use Metalinked\McpUndo\Tests\Fixtures\Tag;
use Metalinked\McpUndo\Tests\Fixtures\UndoableServer;
use Metalinked\McpUndo\Tests\Fixtures\User;

class AccessTest extends TestCase
{
    private User $ann;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ann = User::create(['name' => 'Ann']);
        Post::create(['title' => 'One']);
        Post::create(['title' => 'Two']);
        PostPolicy::$allowed = ['create', 'update', 'delete', 'restore', 'forceDelete'];
        Gate::policy(Post::class, PostPolicy::class);
    }

    private function change(Closure $write): Change
    {
        Script::$run = $write;
        UndoableServer::actingAs($this->ann)->tool(Script::class)->assertOk()->assertSee('Recorded as change');

        return Change::latest('id')->first();
    }

    private function undo(Change $change, ?User $user = null): mixed
    {
        return UndoableServer::actingAs($user ?? $this->ann)->tool(RevertChange::class, ['id' => $change->id]);
    }

    public function test_a_user_who_lost_the_permission_cannot_undo(): void
    {
        $writes = [
            'update' => fn () => Post::find(1)->update(['title' => 'New']),
            'create' => fn () => Post::create(['title' => 'Three']),
            'delete' => fn () => Post::find(2)->delete(),
            'forceDelete' => fn () => Post::find(1)->forceDelete(),
        ];

        foreach ($writes as $ability => $write) {
            $change = $this->change($write);
            $before = DB::table('posts')->orderBy('id')->get()->all();

            PostPolicy::$allowed = array_diff(PostPolicy::$allowed, [$ability]);
            $this->undo($change)->assertHasErrors(["no longer allowed to $ability Post"]);
            $this->assertEquals($before, DB::table('posts')->orderBy('id')->get()->all());

            PostPolicy::$allowed[] = $ability;
            $this->undo($change)->assertOk();
        }
    }

    public function test_the_policy_of_the_model_covers_its_relations(): void
    {
        $tag = Tag::create(['name' => 'a']);
        $change = $this->change(fn () => Post::find(1)->tags()->attach($tag->id));
        PostPolicy::$allowed = [];

        $this->undo($change)->assertHasErrors(['no longer allowed to update Post #1: tags']);
    }

    public function test_what_the_user_could_never_do_is_not_asked(): void
    {
        // The tool, or a listener, writes posts that the user cannot edit by hand
        PostPolicy::$allowed = [];
        $change = $this->change(function () {
            Comment::create(['post_id' => 1, 'body' => 'x']);
            Post::find(1)->increment('views');
        });

        $this->undo($change)->assertOk();
        $this->assertEquals([0, 0], [Comment::count(), Post::find(1)->views]);
    }

    public function test_an_admin_who_sees_all_the_changes_needs_the_permission_too(): void
    {
        McpUndo::authorizeUsing(fn () => true);
        $bob = User::create(['name' => 'Bob']);
        $change = $this->change(fn () => Post::find(1)->update(['title' => 'New']));
        PostPolicy::$only = $this->ann->id;

        $this->undo($change, $bob)->assertHasErrors(['no longer allowed']);
        $this->undo($change)->assertOk();
        PostPolicy::$only = null;
    }

    public function test_code_that_undoes_by_itself_is_not_asked(): void
    {
        $change = $this->change(fn () => Post::find(1)->update(['title' => 'New']));
        PostPolicy::$allowed = [];

        McpUndo::revert($change);

        $this->assertSame('One', Post::find(1)->title);
    }

    public function test_the_records_of_another_tenant_stay_out_of_reach(): void
    {
        // The status plays the tenant
        $tenant = 'a';
        DB::table('posts')->update(['status' => 'a']);
        Post::addGlobalScope('tenant', function ($query) use (&$tenant) {
            $query->where('posts.status', $tenant);
        });

        $changes = [
            $this->change(fn () => Post::find(1)->update(['title' => 'New'])),
            $this->change(fn () => Post::query()->update(['title' => 'Mass'])),
            $this->change(fn () => Post::find(2)->forceDelete()),
            $this->change(fn () => Post::create(['title' => 'Three', 'status' => 'a'])),
        ];
        $before = DB::table('posts')->orderBy('id')->get()->all();

        $tenant = 'b';
        foreach (array_reverse($changes) as $change) {
            $this->undo($change)->assertHasErrors();
        }
        $this->undo($changes[3])->assertHasErrors(['no longer see Post']);
        $this->undo($changes[2])->assertHasErrors(['no longer see Post #2']);
        $this->assertEquals($before, DB::table('posts')->orderBy('id')->get()->all());

        $tenant = 'a';
        foreach (array_reverse($changes) as $change) {
            $this->undo($change)->assertOk();
        }
        $this->assertSame(['One', 'Two'], Post::orderBy('id')->pluck('title')->all());
    }

    public function test_a_scope_that_hides_what_the_tool_itself_hid_is_not_in_the_way(): void
    {
        DB::table('posts')->update(['status' => 'published']);
        Post::addGlobalScope('published', fn ($query) => $query->where('posts.status', 'published'));

        $change = $this->change(fn () => Post::find(1)->update(['status' => 'draft']));
        $this->assertNull(Post::find(1));

        $this->undo($change)->assertOk();
        $this->assertNotNull(Post::find(1));
    }
}
