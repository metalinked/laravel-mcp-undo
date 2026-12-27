<?php

namespace Metalinked\McpUndo\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Recorder;
use Metalinked\McpUndo\Tests\Fixtures\Category;
use Metalinked\McpUndo\Tests\Fixtures\Comment;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\PostWithLatest;
use Metalinked\McpUndo\Tests\Fixtures\Tag;
use RuntimeException;

class RevertTest extends TestCase
{
    private function makePost(array $attributes = []): Post
    {
        return Post::create(['title' => 'Hello', ...$attributes])->fresh();
    }

    private function assertRefused(Change $change, string $message): void
    {
        try {
            McpUndo::revert($change);
            $this->fail('The revert was not refused.');
        } catch (CannotRevert $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function test_an_update_goes_back_to_the_raw_values(): void
    {
        $post = $this->makePost(['meta' => ['a' => 1], 'featured' => true, 'price' => 10]);

        $change = McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['title' => 'New', 'meta' => ['b' => 2], 'featured' => false, 'price' => 12.5]));

        $this->assertSame('update', $change->action);
        $undo = McpUndo::revert($change);

        $post->refresh();
        $this->assertSame(['Hello', ['a' => 1], true], [$post->title, $post->meta, $post->featured]);
        $this->assertEquals(10, $post->price);
        $this->assertSame('revert', $undo->action);
        $this->assertSame($undo->id, $change->fresh()->reverted_by_id);
        $this->assertRefused($change, 'already undone');
        $this->assertRefused($undo, 'cannot be undone');
    }

    public function test_nothing_is_logged_without_changes(): void
    {
        $post = $this->makePost();

        $this->assertNull(McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['title' => 'Hello'])));
        $this->assertSame(0, Change::count());
    }

    public function test_a_failing_callback_writes_nothing(): void
    {
        $post = $this->makePost();

        try {
            McpUndo::record('t', function (Recorder $r) use ($post) {
                $r->update($post, ['title' => 'New']);
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame('Hello', $post->fresh()->title);
        $this->assertSame(0, Change::count());
    }

    public function test_later_edits_are_not_overwritten(): void
    {
        $post = $this->makePost();
        $change = McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['title' => 'New']));
        Post::find($post->id)->update(['title' => 'By a person']);

        $this->assertRefused($change, "Post #{$post->id}: title");
        $this->assertSame('By a person', $post->fresh()->title);
    }

    public function test_editing_other_columns_does_not_block(): void
    {
        $post = $this->makePost();
        $change = McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['title' => 'New']));
        Post::find($post->id)->update(['status' => 'published']);

        McpUndo::revert($change);

        $this->assertSame(['Hello', 'published'], [$post->fresh()->title, $post->fresh()->status]);
    }

    public function test_the_same_row_written_twice(): void
    {
        $post = $this->makePost();

        $change = McpUndo::record('t', function (Recorder $r) use ($post) {
            $r->update($post, ['title' => 'One']);
            $r->update($post, ['title' => 'Two']);
        });
        McpUndo::revert($change);

        $this->assertSame('Hello', $post->fresh()->title);
    }

    public function test_changes_made_by_model_events_are_recorded(): void
    {
        $post = $this->makePost();
        Post::saving(fn (Post $p) => $p->status = 'edited:'.$p->title);

        $change = McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['title' => 'New']));

        $this->assertArrayHasKey('status', $change->entries[0]['after']);
    }

    public function test_a_soft_delete_is_restored_even_behind_a_global_scope(): void
    {
        $post = $this->makePost();
        $change = McpUndo::record('t', fn (Recorder $r) => $r->delete($post));

        $this->assertSame('delete', $change->action);
        $this->assertNull(Post::find($post->id));

        Post::addGlobalScope('none', fn ($query) => $query->whereRaw('1 = 0'));
        McpUndo::revert($change);

        $this->assertNull(Post::withoutGlobalScopes()->find($post->id)->deleted_at);
    }

    public function test_a_hard_delete_is_inserted_again_with_its_uuid(): void
    {
        $tag = Tag::create(['name' => 'php']);
        $change = McpUndo::record('t', fn (Recorder $r) => $r->delete($tag));
        $this->assertSame(0, Tag::count());

        McpUndo::revert($change);

        $this->assertSame([$tag->id, 'php'], [Tag::sole()->id, Tag::sole()->name]);
    }

    public function test_a_force_delete_keeps_its_id_and_timestamps(): void
    {
        $post = $this->makePost(['created_at' => '2020-01-01 10:00:00']);
        $change = McpUndo::record('t', fn (Recorder $r) => $r->delete($post, force: true));

        McpUndo::revert($change);

        $restored = Post::sole();
        $this->assertSame($post->id, $restored->id);
        $this->assertSame('2020-01-01 10:00:00', $restored->created_at->toDateTimeString());
    }

    public function test_an_unused_new_record_is_deleted_by_the_undo(): void
    {
        $change = McpUndo::record('t', fn (Recorder $r) => $r->create(Post::class, ['title' => 'New']));
        $this->assertSame('create', $change->action);

        McpUndo::revert($change);

        $this->assertSame(0, Post::count());
        $this->assertSame(1, Post::withTrashed()->count());
    }

    public function test_an_edited_new_record_is_not_deleted(): void
    {
        $change = McpUndo::record('t', fn (Recorder $r) => $r->create(Post::class, ['title' => 'New']));
        // A column that was left to its database default
        Post::sole()->update(['status' => 'published']);

        $this->assertRefused($change, 'status');
    }

    public function test_a_new_record_with_related_records_is_kept(): void
    {
        $change = McpUndo::record('t', fn (Recorder $r) => $r->create(Post::class, ['title' => 'New']));
        Comment::create(['post_id' => Post::sole()->id, 'body' => 'By a person']);

        $this->assertRefused($change, 'already used by other records (comments)');
        $this->assertSame(1, Post::count());

        config(['mcp-undo.delete_even_if_used' => [Post::class]]);
        McpUndo::revert($change);
        $this->assertSame(0, Post::count());
    }

    public function test_what_hangs_from_a_record_deleted_even_if_used_goes_with_it(): void
    {
        config(['mcp-undo.delete_even_if_used' => '*']);
        $byModel = fn () => Category::create(['name' => 'Food']);
        $byTable = fn () => DB::table('categories')->insert(['name' => 'Food']);
        $quietly = fn () => Category::withoutEvents($byModel);

        foreach ([$byModel, $byTable, $quietly] as $create) {
            $change = McpUndo::record('t', $create);
            $id = DB::table('categories')->value('id');
            $child = DB::table('categories')->insertGetId(['parent_id' => $id, 'name' => 'By a person']);
            DB::table('categories')->insert(['parent_id' => $child, 'name' => 'By a person too']);

            $undo = McpUndo::revert($change);

            $this->assertSame(0, DB::table('categories')->count());
            // The undo tells all that it deleted
            $this->assertCount(3, $undo->entries);
            $this->assertSame(['delete'], array_values(array_unique(array_column($undo->entries, 'op'))));
        }
    }

    public function test_what_the_model_deletes_or_lets_go_with_it_is_not_put_back(): void
    {
        config(['mcp-undo.delete_even_if_used' => [Category::class]]);
        Post::create(['title' => 'Untouched']);
        $change = McpUndo::record('t', fn () => Category::create(['name' => 'Food']));
        DB::table('categories')->insert([['parent_id' => 1, 'name' => 'Deleted'], ['parent_id' => 1, 'name' => 'Kept']]);
        Category::deleting(function (Category $category) {
            $category->children()->where('name', 'Deleted')->delete();
            $category->children()->update(['parent_id' => null]);
            // Nothing to do with the category: this is taken back as always
            Post::query()->update(['title' => 'Touched']);
        });

        $undo = McpUndo::revert($change);

        $this->assertSame([['name' => 'Kept', 'parent_id' => null]], DB::table('categories')->get(['name', 'parent_id'])->map(fn ($row) => (array) $row)->all());
        $this->assertSame('Untouched', Post::sole()->title);
        $this->assertCount(3, $undo->entries);
    }

    public function test_what_the_model_sends_to_the_trash_with_it_stays_there(): void
    {
        config(['mcp-undo.delete_even_if_used' => [Post::class]]);
        $change = McpUndo::record('t', fn () => $this->makePost());
        $child = Post::create(['title' => 'By a person']);
        Comment::create(['post_id' => 1, 'body' => 'By a person']);
        Post::deleting(function (Post $post) use ($child) {
            Comment::where('post_id', $post->id)->delete();
            $post->is($child) ?: $child->delete();
        });

        $undo = McpUndo::revert($change);

        $this->assertSame([0, 0], [Post::count(), Comment::count()]);
        $this->assertNotNull($child->fresh()->deleted_at);
        $this->assertCount(3, $undo->entries);
    }

    public function test_a_row_of_the_same_change_is_not_lost_with_the_record(): void
    {
        config(['mcp-undo.delete_even_if_used' => '*']);
        DB::table('categories')->insert([['name' => 'Old', 'parent_id' => null], ['name' => 'Soups', 'parent_id' => 1]]);

        $change = McpUndo::record('t', function () {
            DB::table('categories')->where('id', 2)->update(['name' => 'Warm soups']);
            $new = Category::create(['name' => 'New']);
            DB::table('categories')->where('id', 2)->update(['parent_id' => $new->id]);
        });
        McpUndo::revert($change);

        $this->assertSame(['Old' => null, 'Soups' => 1], DB::table('categories')->orderBy('id')->pluck('parent_id', 'name')->all());
    }

    public function test_a_notification_that_its_user_read_or_deleted_does_not_block_the_undo(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        $post = $this->makePost();
        $edit = fn () => McpUndo::record('t', function () use ($post) {
            $post->update(['title' => 'New']);
            DB::table('notifications')->insert([
                ['id' => (string) Str::uuid(), 'type' => 'edited', 'data' => 'a'],
                ['id' => (string) Str::uuid(), 'type' => 'edited', 'data' => 'b'],
            ]);
        });

        $change = $edit();
        DB::table('notifications')->where('data', 'a')->update(['read_at' => now()]);
        DB::table('notifications')->where('data', 'b')->delete();
        McpUndo::revert($change);
        $this->assertSame(['Hello', 0], [$post->refresh()->title, DB::table('notifications')->count()]);

        // Reading them is a change like any other when the tool does it
        $edit();
        $read = McpUndo::record('t', fn () => DB::table('notifications')->update(['read_at' => now()]));
        McpUndo::revert($read);
        $this->assertSame(2, DB::table('notifications')->whereNull('read_at')->count());
    }

    public function test_a_refused_undo_leaves_nothing_done_on_another_connection(): void
    {
        config(['database.connections.second' => config('database.connections.'.config('database.default'))]);
        $second = DB::connection('second');

        try {
            $second->getSchemaBuilder()->create('things', function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
            });
            $second->table('things')->insert([['name' => 'a'], ['name' => 'b']]);
            $change = McpUndo::record('t', function () use ($second) {
                $second->table('things')->where('id', 1)->update(['name' => 'a2']);
                $second->table('things')->where('id', 2)->update(['name' => 'b2']);
            });
            $names = fn () => $second->table('things')->orderBy('id')->pluck('name')->all();

            $taken = $second->table('things')->insertGetId(['name' => 'a']);
            $this->assertRefused($change, 'the database refused');
            $this->assertSame(['a2', 'b2', 'a'], $names());

            $second->table('things')->delete($taken);
            McpUndo::revert($change);
            $this->assertSame(['a', 'b'], $names());
        } finally {
            DB::purge('second');
        }
    }

    public function test_the_latest_of_many_is_a_reference_like_the_others(): void
    {
        $create = fn () => McpUndo::record('t', fn () => PostWithLatest::create(['title' => 'New'])->comments()->create(['body' => 'Mine']));

        McpUndo::revert($create());
        $this->assertSame([0, 0], [DB::table('posts')->count(), Comment::count()]);

        $change = $create();
        Comment::create(['post_id' => PostWithLatest::sole()->id, 'body' => 'By a person']);
        $this->assertRefused($change, 'already used by other records (comments)');
    }

    public function test_a_new_record_referenced_by_a_foreign_key_is_kept(): void
    {
        $change = McpUndo::record('t', fn (Recorder $r) => $r->create(Post::class, ['title' => 'New']));
        DB::table('reviews')->insert(['post_id' => Post::sole()->id]);

        $this->assertRefused($change, '(reviews)');
    }

    public function test_a_record_created_by_an_update_is_protected_too(): void
    {
        $post = $this->makePost();
        $change = McpUndo::record('t', function (Recorder $r) use ($post) {
            $r->update($post, ['title' => 'New']);
            $r->create(Post::class, ['title' => 'Translation']);
        });
        Comment::create(['post_id' => Post::where('title', 'Translation')->value('id'), 'body' => 'Hi']);

        $this->assertRefused($change, 'already used');
        $this->assertSame('New', $post->fresh()->title);
    }

    public function test_children_created_by_the_same_change_do_not_block_it(): void
    {
        $change = McpUndo::record('t', function (Recorder $r) {
            $post = $r->create(Post::class, ['title' => 'New']);
            $r->create(Comment::class, ['post_id' => $post->id, 'body' => 'First']);
        });

        McpUndo::revert($change);

        $this->assertSame([0, 0], [Post::count(), Comment::count()]);
    }

    public function test_a_model_can_block_the_revert(): void
    {
        $post = $this->makePost();
        $change = McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['title' => 'New']));
        Post::find($post->id)->update(['status' => 'sent']);

        $this->assertRefused($change, 'already sent');
    }

    public function test_a_later_json_edit_that_only_changes_a_type_blocks_the_revert(): void
    {
        foreach ([[['a' => null], ['a' => 0]], [[1], ['1']], [['a' => false], ['a' => null]], [['abc'], [true]]] as [$agent, $person]) {
            $post = $this->makePost();
            $change = McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['meta' => $agent]));
            Post::find($post->id)->update(['meta' => $person]);

            $this->assertRefused($change, 'meta');
        }
    }

    public function test_generated_columns_do_not_get_in_the_way(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            // PostgreSQL 17 has no virtual ones, and SQLite cannot add a stored one later
            $slug = $table->string('slug')->nullable();
            DB::getDriverName() === 'pgsql' ? $slug->storedAs('lower(title)') : $slug->virtualAs('lower(title)');
        });

        $post = $this->makePost();
        McpUndo::revert(McpUndo::record('t', fn (Recorder $r) => $r->update($post, ['title' => 'New'])));
        $this->assertSame('hello', $post->fresh()->slug);

        McpUndo::revert(McpUndo::record('t', fn (Recorder $r) => $r->delete($post, force: true)));
        $this->assertSame('hello', Post::sole()->slug);
    }

    public function test_pivot_rows_are_restored_with_their_extra_columns(): void
    {
        $post = $this->makePost();
        [$a, $b, $c] = [Tag::create(['name' => 'a']), Tag::create(['name' => 'b']), Tag::create(['name' => 'c'])];
        $post->tags()->attach($a->id, ['position' => 1, 'options' => '{"x":1}']);
        $post->tags()->attach($b->id, ['position' => 2]);

        $change = McpUndo::record('t', fn (Recorder $r) => $r->sync($post, 'tags', [$a->id => ['position' => 9], $c->id]));
        McpUndo::revert($change);

        $tags = $post->tags()->get()->keyBy('name');
        $this->assertEqualsCanonicalizing(['a', 'b'], $tags->keys()->all());
        $this->assertEquals(1, $tags['a']->pivot->position);
        $this->assertJsonStringEqualsJsonString('{"x":1}', $tags['a']->pivot->options);
        $this->assertEquals(2, $tags['b']->pivot->position);
    }

    public function test_a_custom_pivot_model_with_casts_is_not_encoded_twice(): void
    {
        $post = $this->makePost();
        $tag = Tag::create(['name' => 'a']);
        $post->customTags()->attach($tag->id, ['options' => ['x' => 1]]);

        $change = McpUndo::record('t', fn (Recorder $r) => $r->pivot($post, 'customTags', fn ($tags) => $tags->detach()));
        McpUndo::revert($change);

        $this->assertSame(['x' => 1], $post->customTags()->sole()->pivot->options);
    }

    public function test_what_others_add_to_a_relation_later_is_kept(): void
    {
        $post = $this->makePost();
        [$a, $b] = [Tag::create(['name' => 'a']), Tag::create(['name' => 'b'])];
        $change = McpUndo::record('t', fn (Recorder $r) => $r->sync($post, 'tags', [$a->id]));
        $post->tags()->attach($b->id);

        McpUndo::revert($change);

        $this->assertSame(['b'], $post->tags()->pluck('name')->all());
    }

    public function test_a_relation_row_edited_or_added_again_later_blocks_the_revert(): void
    {
        $post = $this->makePost();
        $tag = Tag::create(['name' => 'a']);

        $attached = McpUndo::record('t', fn (Recorder $r) => $r->sync($post, 'tags', [$tag->id]));
        $post->tags()->updateExistingPivot($tag->id, ['position' => 5]);
        $this->assertRefused($attached, "Post #{$post->id}: tags: position");

        $detached = McpUndo::record('t', fn (Recorder $r) => $r->sync($post, 'tags', []));
        $post->tags()->attach($tag->id);
        $this->assertRefused($detached, "Post #{$post->id}: tags was added again");
    }

    public function test_a_database_error_is_reported_as_a_refusal(): void
    {
        $post = $this->makePost();
        $tag = Tag::create(['name' => 'a']);
        $post->tags()->attach($tag->id);
        $change = McpUndo::record('t', fn (Recorder $r) => $r->sync($post, 'tags', []));
        $tag->delete();

        $this->assertRefused($change, 'database refused');
        $this->assertNull($change->fresh()->reverted_by_id);
        $this->assertSame(1, Change::count());
    }

    public function test_detaching_and_force_deleting_in_one_change(): void
    {
        $post = $this->makePost();
        $tag = Tag::create(['name' => 'a']);
        $post->tags()->attach($tag->id, ['position' => 3]);

        $change = McpUndo::record('t', function (Recorder $r) use ($post) {
            $r->sync($post, 'tags', []);
            $r->delete($post, force: true);
        }, subject: $post);

        $this->assertSame('delete', $change->action);
        McpUndo::revert($change);

        $this->assertEquals(3, Post::sole()->tags()->sole()->pivot->position);
    }
}
