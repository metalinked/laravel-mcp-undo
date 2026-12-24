<?php

namespace Metalinked\McpUndo\Tests;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\Tag;
use Metalinked\McpUndo\Tests\Fixtures\User;

/**
 * What a refused undo tells to do with the later edits.
 */
class LaterChangesTest extends TestCase
{
    private const BY_HAND = 'Change it by hand instead.';

    private function record(Closure $write, ?User $user = null): Change
    {
        return McpUndo::record('t', $write, user: $user);
    }

    private function edit(array $values, ?User $user = null): Change
    {
        return $this->record(fn () => Post::query()->withTrashed()->first()->update($values), $user);
    }

    private function refusal(Change $change, ?Authenticatable $user = null, bool $authorize = false): string
    {
        try {
            McpUndo::revert($change, user: $user, authorize: $authorize);
        } catch (CannotRevert $e) {
            return $e->getMessage();
        }

        $this->fail('The revert was not refused.');
    }

    public function test_a_creation_names_the_later_changes_and_following_them_works(): void
    {
        $created = $this->record(fn () => Post::create(['title' => 'Hello']));
        $this->edit(['title' => 'One']);
        $this->edit(['status' => 'published']);

        $this->assertSame(
            'Change #1 was edited afterwards, so undoing it would delete what it created, later edits included (Post #1: title, status). '
            .'Undo changes #3 and #2 first, in that order, if the user wants to lose them too.',
            $this->refusal($created),
        );

        array_map(McpUndo::revert(...), [3, 2, 1]);
        $this->assertSame(0, Post::count());
    }

    public function test_an_update_names_only_the_changes_in_its_way(): void
    {
        Post::create(['title' => 'Hello']);
        $first = $this->edit(['title' => 'One']);
        $this->edit(['status' => 'published']);
        $this->edit(['title' => 'Two']);

        $this->assertStringEndsWith('would overwrite newer work (Post #1: title). Undo change #3 first, if the user wants to lose it too.', $this->refusal($first));

        McpUndo::revert(3);
        McpUndo::revert($first);
        $this->assertSame(['Hello', 'published'], [Post::sole()->title, Post::sole()->status]);
    }

    public function test_later_edits_of_the_later_changes_count_too(): void
    {
        Post::create(['title' => 'Hello']);
        $first = $this->edit(['title' => 'One']);
        $this->edit(['title' => 'Two', 'status' => 'published']);
        $this->edit(['status' => 'archived']);

        $this->assertStringContainsString('Undo changes #3 and #2 first', $this->refusal($first));

        array_map(McpUndo::revert(...), [3, 2, 1]);
        $this->assertSame(['Hello', 'draft'], [Post::sole()->title, Post::sole()->status]);
    }

    public function test_changes_already_undone_are_not_named(): void
    {
        Post::create(['title' => 'Hello']);
        $first = $this->edit(['title' => 'One']);
        McpUndo::revert($this->edit(['title' => 'Two']));
        $third = $this->edit(['title' => 'Three']);

        $this->assertStringContainsString("Undo change #{$third->id} first", $this->refusal($first));
    }

    public function test_edits_from_outside_leave_the_message_as_it_was(): void
    {
        $created = $this->record(fn () => Post::create(['title' => 'Hello']));
        $this->edit(['title' => 'One']);
        Post::sole()->update(['status' => 'published']);

        $message = $this->refusal($created);
        $this->assertStringEndsWith(self::BY_HAND, $message);
        $this->assertStringContainsString('would delete what it created', $message);
        $this->assertStringNotContainsString('#2', $message);
    }

    public function test_an_edit_from_outside_on_top_or_in_between_leaves_it_too(): void
    {
        Post::create(['title' => 'Hello']);
        $first = $this->edit(['title' => 'One']);
        Post::sole()->update(['title' => 'By a person']);
        $second = $this->edit(['title' => 'Two']);
        $this->assertStringEndsWith(self::BY_HAND, $this->refusal($first));

        Post::sole()->update(['title' => 'By a person again']);
        $this->assertStringEndsWith(self::BY_HAND, $this->refusal($second));
    }

    public function test_changes_the_user_cannot_see_are_not_named(): void
    {
        [$ann, $bob] = [User::create(['name' => 'Ann']), User::create(['name' => 'Bob'])];
        Post::create(['title' => 'Hello']);
        $first = $this->edit(['title' => 'One'], $ann);
        $this->edit(['title' => 'Two'], $bob);
        $this->edit(['title' => 'Three'], $ann);

        $message = $this->refusal($first, $ann, authorize: true);
        $this->assertStringEndsWith(self::BY_HAND, $message);
        $this->assertStringNotContainsString('#2', $message);

        McpUndo::authorizeUsing(fn () => true);
        $this->assertStringContainsString('Undo changes #3 and #2 first', $this->refusal($first, $ann, authorize: true));
    }

    public function test_changes_that_cannot_be_undone_are_not_named(): void
    {
        Post::create(['title' => 'Hello']);
        $first = $this->edit(['title' => 'One']);
        $second = $this->edit(['title' => 'Two']);
        McpUndo::blockRevertUsing(fn (Change $change) => $change->is($second) ? 'it was published.' : null);

        $this->assertStringEndsWith(self::BY_HAND, $this->refusal($first));
    }

    public function test_a_later_deletion_is_named(): void
    {
        Post::create(['title' => 'Hello']);
        $first = $this->edit(['title' => 'One']);
        $this->record(fn () => Post::sole()->forceDelete());

        $this->assertStringContainsString('no longer exists). Undo change #2 first', $this->refusal($first));

        McpUndo::revert(2);
        McpUndo::revert($first);
        $this->assertSame('Hello', Post::sole()->title);
    }

    public function test_relations_name_them_too(): void
    {
        $post = Post::create(['title' => 'Hello']);
        [$a, $b] = [Tag::create(['name' => 'a']), Tag::create(['name' => 'b'])];
        $post->tags()->sync([$a->id]);
        $first = $this->record(fn () => $post->tags()->sync([$b->id]));
        $this->record(fn () => $post->tags()->sync([$a->id]));

        $this->assertStringContainsString('Undo change #2 first', $this->refusal($first));

        McpUndo::revert(2);
        McpUndo::revert($first);
        $this->assertSame([$a->id], $post->tags()->pluck('tags.id')->all());
    }

    public function test_rows_without_a_key_name_them_too(): void
    {
        $row = ['post_id' => 1, 'user_id' => 1, 'role' => 'editor'];
        $first = $this->record(fn () => DB::table('post_user')->insert($row));
        $this->record(fn () => DB::table('post_user')->delete());

        $this->assertStringContainsString('Undo change #2 first', $this->refusal($first));

        McpUndo::revert(2);
        McpUndo::revert($first);
        $this->assertSame(0, DB::table('post_user')->count());
    }

    /**
     * Whatever the mix, doing what the message says always ends in the undo.
     */
    public function test_the_advice_is_always_good(): void
    {
        mt_srand(7);
        $named = 0;

        for ($round = 0; $round < 40; $round++) {
            DB::table('mcp_undo_changes')->delete();
            DB::table('posts')->delete();
            Post::create(['title' => 'Hello', 'price' => 1]);
            $changes = [];

            for ($i = 0; $i < 6; $i++) {
                $values = array_filter(['title' => "t$i", 'status' => "s$i", 'price' => $i + 2], fn () => mt_rand(0, 2) === 0) ?: ['title' => "t$i"];
                mt_rand(0, 9) === 0 ? Post::sole()->update($values) : $changes[] = $this->edit($values);
            }

            $target = $changes[0];

            try {
                McpUndo::revert($target);

                continue;
            } catch (CannotRevert $e) {
                if (! preg_match('/Undo changes? (.+) first/', $e->getMessage(), $found)) {
                    $this->assertStringEndsWith(self::BY_HAND, $e->getMessage());

                    continue;
                }
            }

            preg_match_all('/\d+/', $found[1], $ids);
            array_map(fn (string $id) => McpUndo::revert((int) $id), $ids[0]);
            $this->assertNotNull(McpUndo::revert($target)->id);
            $named++;
        }

        $this->assertGreaterThan(10, $named);
    }
}
