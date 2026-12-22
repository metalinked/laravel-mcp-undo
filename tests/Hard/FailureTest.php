<?php

namespace Metalinked\McpUndo\Tests\Hard;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Metalinked\McpUndo\Capture;
use Metalinked\McpUndo\Exceptions\CannotRevert;
use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;
use Metalinked\McpUndo\Tracker;
use Ramsey\Uuid\Uuid;

class FailureTest extends HardTestCase
{
    public function test_a_tool_writes_the_same_with_the_package_failing(): void
    {
        // So that two runs of the same writes are comparable
        $this->freezeTime();
        $uuids = 0;
        Str::createUuidsUsing(function () use (&$uuids) {
            return Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$uuids));
        });

        $seed = $this->firstSeed();
        $end = microtime(true) + $this->seconds();

        do {
            mt_srand(++$seed);
            [$names, $write] = $this->mix(4);
            $rate = mt_rand(0, 3) * 8;
            $message = 'HARD_SEED='.($seed - 1).": $names";

            $uuids = 0;
            $this->freshDatabase();
            $before = $this->picture();
            app(Capture::class)->suspend($write);
            $expected = $this->picture();

            $uuids = 0;
            $this->freshDatabase();
            $failing = true;
            DB::connection()->beforeExecuting(function () use (&$failing, $rate) {
                if ($failing && mt_rand(1, 100) <= $rate && in_array(Tracker::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
                    // A real error, since on PostgreSQL it spoils the open transaction
                    DB::connection()->getPdo()->exec('select nothing_like_this from posts');
                }
            });
            $this->runTool($write);
            $failing = false;

            $this->assertEquals($expected, $this->picture(), $message);

            if (! $change = Change::first()) {
                continue;
            }

            try {
                McpUndo::revert($change);
                $this->assertEquals($before, $this->picture(), $message);
            } catch (CannotRevert) {
                $this->assertEquals($expected, $this->picture(), $message);
            }
        } while (microtime(true) < $end);

        Str::createUuidsNormally();
    }
}
