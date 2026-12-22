<?php

namespace Metalinked\McpUndo\Tests;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Queue\Queueable as QueueableJob;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\Schema;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use RuntimeException;

/**
 * An undo runs the model events of the application, and nobody should get an email for it.
 */
class MessagesTest extends TestCase
{
    /** @var list<bool> What isReverting() answered in the listener */
    public static array $reverting = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from', ['address' => 'app@example.com', 'name' => 'App']);
    }

    private function sent(): int
    {
        return count(Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    private function changeAndUndo(): void
    {
        self::$reverting = [];
        $post = Post::create(['title' => 'Hello']);
        Post::updated(function () {
            self::$reverting[] = McpUndo::isReverting();
            Mail::raw('Updated', fn ($message) => $message->to('ann@example.com'));
            Notifications::route('mail', 'ann@example.com')->notify(new PostUpdated);
            Notifications::route('mail', 'ann@example.com')->notify(new QueuedPostUpdated);
            dispatch(new SendsMail);
        });

        McpUndo::revert(McpUndo::record('t', fn ($changes) => $changes->update($post, ['title' => 'New'])));
        $this->assertSame('Hello', $post->fresh()->title);
    }

    public function test_an_undo_sends_nothing(): void
    {
        $this->changeAndUndo();

        // Four from the change, none from the undo
        $this->assertSame(4, $this->sent());
        $this->assertSame([false, true], self::$reverting);
        $this->assertFalse(McpUndo::isReverting());
    }

    public function test_an_application_can_ask_for_the_messages(): void
    {
        config(['mcp-undo.send_messages' => true]);
        $this->changeAndUndo();

        $this->assertSame(8, $this->sent());
    }

    public function test_what_an_undo_leaves_in_the_queue_sends_nothing_later(): void
    {
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        config(['queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90]]);

        $this->changeAndUndo();
        $this->assertSame([2, 4], [$this->sent(), DB::table('jobs')->count()]);

        // In another process, and with a job of the application at the end
        dispatch(new SendsMail);
        Artisan::call('queue:work', ['--stop-when-empty' => true]);

        $this->assertSame([5, 0], [$this->sent(), DB::table('jobs')->count()]);
        $this->assertFalse(McpUndo::isReverting());
    }

    public function test_a_job_that_fails_does_not_silence_the_next_ones(): void
    {
        $post = Post::create(['title' => 'Hello']);
        Post::updated(fn () => McpUndo::isReverting() && rescue(fn () => dispatch_sync(new Fails), report: false));
        McpUndo::revert(McpUndo::record('t', fn ($changes) => $changes->update($post, ['title' => 'New'])));

        $this->assertFalse(McpUndo::isReverting());
        dispatch(new SendsMail);
        $this->assertSame(1, $this->sent());
    }

    public function test_a_refused_undo_does_not_silence_the_application(): void
    {
        $post = Post::create(['title' => 'Hello']);
        $change = McpUndo::record('t', fn ($changes) => $changes->update($post, ['title' => 'New']));
        $post->fresh()->update(['title' => 'Newer']);

        rescue(fn () => McpUndo::revert($change), report: false);

        $this->assertNull(Change::find($change->id)->reverted_by_id);
        $this->assertFalse(McpUndo::isReverting());
    }
}

class PostUpdated extends Notification
{
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)->line('Updated');
    }
}

class QueuedPostUpdated extends PostUpdated implements ShouldQueue
{
    use Queueable;
}

class SendsMail implements ShouldQueue
{
    use QueueableJob;

    public function handle(): void
    {
        Mail::raw('Updated', fn ($message) => $message->to('ann@example.com'));
    }
}

class Fails implements ShouldQueue
{
    use QueueableJob;

    public function handle(): void
    {
        throw new RuntimeException('No.');
    }
}
