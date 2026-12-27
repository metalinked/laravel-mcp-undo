<?php

namespace Metalinked\McpUndo\Tests;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Server\Methods\CallTool;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Mcp\RecordingCallTool;
use Metalinked\McpUndo\Models\Change;
use RuntimeException;

class CheckTest extends TestCase
{
    public function test_it_passes_and_leaves_nothing_behind(): void
    {
        $this->artisan('mcp-undo:check')->expectsOutputToContain('OK')->assertSuccessful();

        $this->assertSame(0, Change::count());
    }

    public function test_it_fails_when_the_table_is_missing(): void
    {
        Schema::drop('mcp_undo_changes');

        $this->artisan('mcp-undo:check')->expectsOutputToContain('php artisan migrate')->assertFailed();
    }

    public function test_it_fails_when_the_table_is_from_an_older_version(): void
    {
        Schema::table('mcp_undo_changes', fn (Blueprint $table) => $table->dropColumn('user_type'));

        $this->artisan('mcp-undo:check')->expectsOutputToContain('php artisan migrate')->assertFailed();
    }

    // As if a new version of laravel/mcp called the tools in another way
    public function test_it_fails_when_nothing_is_recorded(): void
    {
        $this->app->bind(RecordingCallTool::class, CallTool::class);

        $this->artisan('mcp-undo:check')->expectsOutputToContain('not all recorded')->assertFailed();
    }

    // As if a new version of Laravel did not announce its queries
    public function test_it_fails_when_laravel_does_not_announce_the_writes(): void
    {
        Event::forget(QueryExecuted::class);

        $this->artisan('mcp-undo:check')->expectsOutputToContain('did not put everything back')->assertFailed();
    }

    public function test_it_runs_without_what_the_application_added(): void
    {
        McpUndo::authorizeUsing(fn () => false);
        McpUndo::blockRevertUsing(fn () => 'never.');
        McpUndo::afterReverting(fn () => throw new RuntimeException('boom'));

        $this->artisan('mcp-undo:check')->assertSuccessful();

        // And it is still there afterwards
        $this->assertFalse(McpUndo::allows(null, new Change));
    }
}
