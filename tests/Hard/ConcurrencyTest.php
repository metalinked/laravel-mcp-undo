<?php

namespace Metalinked\McpUndo\Tests\Hard;

use Illuminate\Support\Facades\DB;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tests\Fixtures\Post;
use PDOException;

/**
 * Several processes move amounts between the same rows and undo each other's changes. If
 * anything is written or undone by halves, or over somebody else's edit, the total changes.
 */
class ConcurrencyTest extends HardTestCase
{
    private const WORKERS = 4;

    private const ROWS = 6;

    protected function defineDatabaseMigrations(): void
    {
        if (! getenv('HARD_WORKER')) {
            parent::defineDatabaseMigrations();
        }
    }

    public function test_the_total_never_changes(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite in memory has a single process.');
        }

        if (getenv('HARD_WORKER')) {
            $this->work();

            return;
        }

        foreach (range(1, self::ROWS) as $i) {
            Post::create(['title' => "Account $i", 'views' => 1_000_000]);
        }

        $command = [PHP_BINARY, ...$this->phpOptions(), 'vendor/bin/phpunit', '--testsuite', 'Hard', '--filter', 'ConcurrencyTest', '--do-not-cache-result'];
        $workers = [];

        foreach (range(1, self::WORKERS) as $i) {
            $log = tmpfile();
            $workers[] = [proc_open($command, [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], $log, $log], $pipes, dirname(__DIR__, 2), [...getenv(), 'HARD_WORKER' => (string) $i]), $log];
        }

        foreach ($workers as [$process, $log]) {
            do {
                usleep(50_000);
                $status = proc_get_status($process);
            } while ($status['running']);

            rewind($log);
            $this->assertSame(0, $status['exitcode'], stream_get_contents($log));
        }

        $this->assertGreaterThan(self::WORKERS * 5, Change::count());
        $this->assertGreaterThan(0, Change::where('action', Change::REVERT)->count());
        $this->assertEquals(self::ROWS * 1_000_000, DB::table('posts')->sum('views'));
    }

    private function work(): void
    {
        mt_srand(getmypid());
        $end = microtime(true) + $this->seconds();

        do {
            [$from, $to, $amount] = [mt_rand(1, self::ROWS), mt_rand(1, self::ROWS), mt_rand(1, 9)];
            $done = false;

            $response = $this->runTool(function () use ($from, $to, $amount, &$done) {
                try {
                    DB::transaction(function () use ($from, $to, $amount) {
                        Post::where('id', $from)->decrement('views', $amount);
                        usleep(mt_rand(0, 1500));
                        Post::find($to)->increment('views', $amount);
                    }, 5);
                    $done = true;
                } catch (PDOException $e) {
                    // Still deadlocked after five tries. Anything else is a failure
                    if (! preg_match('/deadlock|serializ|lock wait/i', $e->getMessage())) {
                        throw $e;
                    }
                }
            })->assertOk();

            // To the same row, nothing changes and there is nothing to record
            if (! $done || $from === $to) {
                continue;
            }

            $response->assertSee('Recorded as change');

            if (mt_rand(1, 4) === 1) {
                try {
                    McpUndo::revert(Change::latest('id')->first());
                } catch (CannotRevert) {
                }
            }
        } while (microtime(true) < $end);

        $this->assertTrue(true);
    }

    /**
     * @return list<string>
     */
    private function phpOptions(): array
    {
        return ($extensions = getenv('HARD_PHP_OPTIONS')) ? explode(' ', $extensions) : [];
    }
}
