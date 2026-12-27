<?php

namespace Metalinked\McpUndo\Tests;

use App\Models\Note;
use Closure;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Mcp\Tools\RevertChange;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tests\Fixtures\Comment;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use Metalinked\McpUndo\Tests\Fixtures\Script;
use Metalinked\McpUndo\Tests\Fixtures\Tag;
use Metalinked\McpUndo\Tests\Fixtures\UndoableServer;
use Metalinked\McpUndo\Tests\Fixtures\User;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * What an application can add to an undo: its reasons to refuse it, and what to do after it.
 */
class HooksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__.'/Fixtures/app/Models/Note.php';
        $this->app->useAppPath(__DIR__.'/Fixtures/app');
        // Laravel reads it from the composer.json of the application
        (fn () => $this->namespace = 'App\\')->call($this->app);
        spl_autoload_register([self::class, 'loadBroken']);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister([self::class, 'loadBroken']);
        Relation::morphMap([], false);

        parent::tearDown();
    }

    public static function loadBroken(string $class): void
    {
        if ($class === 'App\Models\Broken') {
            require __DIR__.'/Fixtures/app/Models/Broken.php';
        }
    }

    private function change(Closure $write): Change
    {
        Script::$run = $write;
        UndoableServer::tool(Script::class)->assertOk();

        return Change::query()->latest('id')->firstOrFail();
    }

    private function assertRefused(Change $change, string $message): void
    {
        try {
            McpUndo::revert($change);
        } catch (CannotRevert $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertNull($change->fresh()->reverted_by_id);

            return;
        }

        $this->fail('The revert was not refused.');
    }

    /**
     * @return array<string, array{Closure(): mixed}>
     */
    public static function writesToANote(): array
    {
        return [
            'the model' => [fn () => Note::query()->find(1)->update(['post_id' => null])],
            'a mass update' => [fn () => Note::query()->update(['post_id' => null])],
            'the query builder' => [fn () => DB::table('notes')->update(['post_id' => null])],
            'SQL' => [fn () => DB::update('update notes set post_id = null where id = ?', [1])],
            'a foreign key' => [fn () => Post::query()->find(1)->forceDelete()],
        ];
    }

    #[DataProvider('writesToANote')]
    public function test_a_model_can_refuse_however_its_row_was_written(Closure $write): void
    {
        Post::create(['title' => 'Hello']);
        Note::create(['post_id' => 1, 'body' => 'draft']);
        $change = $this->change($write);

        DB::table('notes')->update(['body' => 'printed']);
        $this->assertRefused($change, 'note 1 is printed.');

        DB::table('notes')->update(['body' => 'draft']);
        McpUndo::revert($change);
        $this->assertEquals(1, DB::table('notes')->value('post_id'));
    }

    public function test_a_deleted_row_is_asked_as_it_was(): void
    {
        Note::create(['body' => 'printed']);

        $this->assertRefused($this->change(fn () => DB::table('notes')->delete()), 'note 1 is printed.');
    }

    public function test_a_model_of_the_morph_map_is_found_too(): void
    {
        $this->app->useAppPath(__DIR__.'/nowhere');
        Note::create(['body' => 'draft']);
        $change = $this->change(fn () => DB::table('notes')->update(['body' => 'printed']));
        $this->assertCount(0, $change->affectedModels());

        Relation::morphMap(['note' => Note::class]);
        $this->assertRefused($change, 'note 1 is printed.');
    }

    public function test_the_records_of_a_change(): void
    {
        $post = Post::create(['title' => 'Hello']);
        $gone = Post::create(['title' => 'Old']);
        $tag = Tag::create(['id' => '11111111-1111-4111-8111-111111111111', 'name' => 'a']);
        $user = User::create(['name' => 'Ann']);
        Note::create(['body' => 'one']);

        $change = $this->change(function () use ($post, $gone, $tag, $user) {
            $post->tags()->attach($tag);
            Post::query()->find($post->id)->update(['title' => 'New']);
            Post::query()->find($gone->id)->forceDelete();
            Comment::create(['post_id' => $post->id, 'body' => 'x']);
            DB::table('notes')->update(['body' => 'two']);
            DB::table('post_user')->insert(['post_id' => $post->id, 'user_id' => $user->id]);
        });

        // Tags and post_user have no model behind the rows that were written
        $records = $change->affectedModels();
        $names = $records->map(fn ($record) => class_basename($record).' '.$record->getKey())->sort()->values()->all();
        $this->assertSame(['Comment 1', 'Note 1', "Post {$post->id}", "Post {$gone->id}"], $names);

        $find = fn (string $class, mixed $id) => $records->first(fn ($record) => $record instanceof $class && $record->getKey() == $id);
        $this->assertSame(['New', true], [$find(Post::class, $post->id)->title, $find(Post::class, $post->id)->exists]);
        $this->assertSame(['Old', false], [$find(Post::class, $gone->id)->title, $find(Post::class, $gone->id)->exists]);
        $this->assertSame('two', $find(Note::class, 1)->body);
    }

    public function test_what_a_change_wrote_in_a_record(): void
    {
        [$post, $other] = [Post::create(['title' => 'Hello']), Post::create(['title' => 'Other'])];
        $note = Note::create(['body' => 'one']);

        $change = $this->change(function () use ($post) {
            Post::query()->find($post->id)->update(['title' => 'New']);
            DB::table('notes')->update(['body' => 'two']);
            Comment::create(['post_id' => $post->id, 'body' => 'x']);
        });

        $this->assertSame([true, true, false], [$change->wrote($post), $change->wrote($post, 'title'), $change->wrote($post, 'status')]);
        $this->assertSame([true, false], [$change->wrote($note, 'body'), $change->wrote($note, 'post_id')]);
        $this->assertTrue($change->wrote(Comment::query()->firstOrFail(), 'post_id'));

        // Another record, and one of another table with the same id
        $this->assertSame([false, false], [$change->wrote($other), $change->wrote(User::create(['name' => 'Ann']))]);
    }

    public function test_what_a_record_had_before_a_change(): void
    {
        $post = Post::create(['title' => 'Hello', 'meta' => ['a' => 1]]);
        $gone = Post::create(['title' => 'Old', 'status' => 'approved']);
        $note = Note::create(['body' => 'one']);

        $change = $this->change(function () use ($post, $gone) {
            Post::query()->find($post->id)->update(['title' => 'New', 'meta' => ['a' => 2], 'price' => 5]);
            Post::query()->find($gone->id)->forceDelete();
            DB::table('notes')->update(['body' => 'two']);
            Comment::create(['post_id' => $post->id, 'body' => 'x']);
        });

        $this->assertSame(['Hello', 'one'], [$change->before($post, 'title'), $change->before($note, 'body')]);
        $this->assertSame(['Old', 'approved'], [$change->before($gone, 'title'), $change->before($gone, 'status')]);
        $this->assertSame(['a' => 1], json_decode($change->before($post, 'meta'), true));

        // It was null, it was not written, the record is new, and another record
        $this->assertNull($change->before($post, 'price'));
        $this->assertNull($change->before($post, 'status'));
        $this->assertNull($change->before(Comment::query()->firstOrFail(), 'body'));
        $this->assertNull($change->before(Post::create(['title' => 'Other']), 'title'));
    }

    public function test_a_query_that_fails_after_an_undo_is_not_taken_for_the_undo(): void
    {
        $post = Post::create(['title' => 'Hello']);
        $change = $this->change(fn () => $post->update(['title' => 'New']));
        McpUndo::afterReverting(fn () => DB::table('not_a_table')->count());

        try {
            McpUndo::revert($change);
            $this->fail('It did not fail.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('not_a_table', $e->getMessage());
        }

        $this->assertSame('New', $post->refresh()->title);
    }

    public function test_a_change_is_read_once_however_many_records_are_asked_about(): void
    {
        DB::table('notes')->insert(array_fill(0, 50, ['body' => 'one']));
        $change = $this->change(fn () => DB::table('notes')->update(['body' => 'two']))->fresh();
        $encrypter = Crypt::getFacadeRoot();
        Crypt::partialMock()->shouldReceive('decryptString')->once()->andReturnUsing($encrypter->decryptString(...));

        $records = $change->affectedModels();

        $this->assertCount(50, $records->filter(fn (Note $note) => $change->wrote($note, 'body') && $change->before($note, 'body') === 'one'));

        // Unless its entries change
        Crypt::swap($encrypter);
        $change->entries = [];
        $this->assertFalse($change->wrote($records->first()));
        $this->assertTrue(unserialize(serialize($change))->is($change));
    }

    public function test_the_records_of_a_change_whose_model_was_removed(): void
    {
        $post = Post::create(['title' => 'Hello']);
        $change = $this->change(fn () => Post::query()->find($post->id)->update(['title' => 'New']));
        $change->update(['entries' => array_map(fn (array $entry) => ['model' => 'App\Models\Removed'] + $entry, $change->entries)]);

        $this->assertCount(0, $change->affectedModels());
    }

    public function test_one_place_can_refuse_any_undo(): void
    {
        $post = Post::create(['title' => 'Hello', 'status' => 'draft']);
        $comment = Comment::create(['post_id' => $post->id, 'body' => 'a']);
        McpUndo::blockRevertUsing(fn (Change $change) => $change->affectedModels()
            ->map(fn ($record) => $record instanceof Comment ? $record->post : $record)
            ->contains(fn ($record) => $record instanceof Post && $record->status !== 'draft') ? 'the post is not a draft any more.' : null);

        $change = $this->change(fn () => $comment->fresh()->update(['body' => 'b']));
        $post->update(['status' => 'published']);
        $this->assertRefused($change, "Change #{$change->id} cannot be undone: the post is not a draft any more.");
        UndoableServer::tool(RevertChange::class, ['id' => $change->id])->assertHasErrors(['not a draft any more']);
        $this->assertSame('b', $comment->fresh()->body);

        $post->update(['status' => 'draft']);
        McpUndo::revert($change);
        $this->assertSame('a', $comment->fresh()->body);
    }

    public function test_every_reason_to_refuse_counts(): void
    {
        $post = Post::create(['title' => 'Hello']);
        $change = $this->change(fn () => Post::query()->find($post->id)->update(['title' => 'New']));
        [$first, $second] = ['the first says no.', 'the second says no.'];
        McpUndo::blockRevertUsing(function () use (&$first) {
            return $first;
        });
        McpUndo::blockRevertUsing(function () use (&$second) {
            return $second;
        });

        $this->assertRefused($change, 'the first says no.');
        $first = null;
        $this->assertRefused($change, 'the second says no.');
        $second = null;
        McpUndo::revert($change);
        $this->assertSame('Hello', $post->fresh()->title);
    }

    public function test_all_that_comes_after_an_undo_runs_in_order(): void
    {
        $post = Post::create(['title' => 'Hello']);
        $seen = null;
        McpUndo::afterReverting(function (Change $undo) {
            $undo->affectedModels()->each->update(['status' => 'draft again']);
        });
        McpUndo::afterReverting(function (Change $undo) use (&$seen, $post) {
            $seen = $undo->wrote($post, 'status');
            Comment::create(['post_id' => $post->id, 'body' => 'undone']);
        });

        $undo = McpUndo::revert($this->change(fn () => Post::query()->find($post->id)->update(['title' => 'New'])))->fresh();

        $this->assertTrue($seen);
        $this->assertSame([true, true], [$undo->wrote($post, 'status'), $undo->wrote(Comment::query()->firstOrFail())]);
    }

    // An approval was given to what the post said then, not to what it says now
    public function test_what_is_written_after_an_undo_is_part_of_it(): void
    {
        $post = Post::create(['title' => 'Reviewed', 'status' => 'approved', 'price' => 10]);
        $seen = null;
        McpUndo::afterReverting(function (Change $undo, Change $original) use (&$seen) {
            $seen = [$undo->action, $original->reverted_by_id === $undo->id, McpUndo::isReverting(), $undo->affectedModels()->first()->status];
            $undo->affectedModels()->filter(fn ($record) => $undo->wrote($record, 'status'))->each->update(['status' => 'draft', 'featured' => true]);
            Comment::create(['post_id' => $undo->subject_id, 'body' => 'undone']);
        });

        $change = $this->change(fn () => Post::query()->find($post->id)->update(['title' => 'By the agent', 'status' => 'draft']));
        $post->fresh()->update(['price' => 99]);

        UndoableServer::tool(RevertChange::class, ['id' => $change->id])->assertOk()->assertDontSee('approved')->assertSee('undone');

        $this->assertSame(['revert', true, true, 'approved'], $seen);
        $this->assertSame(['Reviewed', 'draft', '99.00'], [$post->fresh()->title, $post->fresh()->status, number_format((float) $post->fresh()->price, 2)]);

        $undo = Change::query()->latest('id')->firstOrFail();
        $this->assertCount(2, $undo->entries);
        [$entry, $comment] = $undo->entries;
        $this->assertEquals(['title' => 'By the agent', 'status' => 'draft', 'featured' => 0], $entry['before']);
        $this->assertEquals(['title' => 'Reviewed', 'status' => 'draft', 'featured' => 1], $entry['after']);
        $this->assertSame(['create', 'undone'], [$comment['op'], $comment['after']['body']]);
    }

    public function test_a_record_that_came_back_can_be_deleted_after_the_undo(): void
    {
        $post = Post::create(['title' => 'Hello']);
        McpUndo::afterReverting(fn (Change $undo) => $undo->affectedModels()->each(fn ($record) => $record->forceDelete()));

        $undo = McpUndo::revert($this->change(fn () => Post::query()->find($post->id)->forceDelete()));

        $this->assertSame([0, []], [Post::withTrashed()->count(), $undo->fresh()->entries]);
    }

    public function test_nothing_is_undone_when_what_comes_after_fails(): void
    {
        $post = Post::create(['title' => 'Hello']);
        $change = $this->change(fn () => Post::query()->find($post->id)->update(['title' => 'New']));

        $failure = new CannotRevert('The menu would be left without a price.');
        McpUndo::afterReverting(function () use (&$failure) {
            Comment::create(['post_id' => 1, 'body' => 'undone']);

            throw $failure;
        });
        $this->assertRefused($change, 'without a price');

        $failure = new RuntimeException('boom');

        try {
            McpUndo::revert($change);
            $this->fail('The failure did not reach the application.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(['New', 0, 1], [$post->fresh()->title, Comment::count(), Change::count()]);
    }

    /**
     * A note whose body is the path of its file, and a tool that replaces it.
     */
    private function replaceFile(Closure $delete): Change
    {
        Storage::fake('files');
        Storage::disk('files')->put('old.pdf', 'old');
        Storage::disk('files')->put('new.pdf', 'new');
        Note::updated(fn (Note $note) => $note->wasChanged('body') && $delete($note->getOriginal('body')));
        Note::create(['body' => 'old.pdf']);

        return $this->change(fn () => Note::query()->find(1)->update(['body' => 'new.pdf']));
    }

    // The README has these two as the way to handle files
    public function test_an_undo_that_would_lose_a_file_can_be_refused(): void
    {
        McpUndo::blockRevertUsing(fn (Change $change) => $change->affectedModels()
            ->contains(fn ($record) => $record instanceof Note && $change->before($record, 'body')) ? 'its old file was deleted.' : null);

        $change = $this->replaceFile(fn (string $path) => Storage::disk('files')->delete($path));

        $this->assertRefused($change, 'its old file was deleted.');
        $this->assertSame(['new.pdf'], Storage::disk('files')->allFiles());

        // Another column, and a new record
        McpUndo::revert($this->change(fn () => Note::query()->find(1)->update(['post_id' => Post::create(['title' => 'Hello'])->id])));
        McpUndo::revert($this->change(fn () => Note::create(['body' => 'other.pdf'])));
        $this->assertSame(['new.pdf'], Note::query()->pluck('body')->all());
    }

    public function test_a_file_deleted_after_the_commit_is_kept_when_the_undo_fails(): void
    {
        $change = $this->replaceFile(fn (string $path) => DB::afterCommit(fn () => Storage::disk('files')->delete($path)));
        $this->assertSame(['new.pdf'], Storage::disk('files')->allFiles());

        $fail = true;
        McpUndo::afterReverting(function () use (&$fail) {
            $fail && throw new CannotRevert('Not now.');
        });
        $this->assertRefused($change, 'Not now.');
        $this->assertSame(['new.pdf'], Storage::disk('files')->allFiles());

        $fail = false;
        McpUndo::revert($change);
        $this->assertSame([], Storage::disk('files')->allFiles());
    }
}
