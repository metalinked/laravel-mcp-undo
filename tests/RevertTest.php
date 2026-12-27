<?php

namespace Metalinked\McpUndo\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Recorder;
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
