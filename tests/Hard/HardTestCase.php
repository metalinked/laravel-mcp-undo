<?php

namespace Metalinked\McpUndo\Tests\Hard;

use Closure;
use Illuminate\Support\Facades\DB;
use Metalinked\McpUndo\Tests\Fixtures\Script;
use Metalinked\McpUndo\Tests\Fixtures\UndoableServer;
use Metalinked\McpUndo\Tests\RoundTripTest;
use Metalinked\McpUndo\Tests\TestCase;
use Monolog\Handler\NullHandler;
use ReflectionMethod;
use Throwable;

/**
 * Tests that look for trouble during HARD_SECONDS (10 by default). They are not part of the
 * usual suite: vendor/bin/phpunit --testsuite Hard
 */
abstract class HardTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('logging.channels.null', ['driver' => 'monolog', 'handler' => NullHandler::class]);
        $app['config']->set('logging.default', 'null');
    }

    protected function seconds(): float
    {
        return (float) (getenv('HARD_SECONDS') ?: 10);
    }

    // HARD_SEED repeats a run, or gives each of several processes its own
    protected function firstSeed(): int
    {
        return (int) (getenv('HARD_SEED') ?: random_int(1, 1_000_000_000));
    }

    protected function freshDatabase(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::purge();
        }

        $this->defineDatabaseMigrations();
        (new ReflectionMethod(RoundTripTest::class, 'seedDatabase'))->invoke(new RoundTripTest('hard'));
    }

    protected function picture(): array
    {
        return (new ReflectionMethod(RoundTripTest::class, 'picture'))->invoke(new RoundTripTest('hard'));
    }

    /**
     * Some of the writes of RoundTripTest, one after another. Mixed at random, a few fail.
     *
     * @return array{string, Closure}
     */
    protected function mix(int $most): array
    {
        $writes = array_map(fn (array $case) => $case[0], RoundTripTest::writes());
        $names = array_map(fn () => array_keys($writes)[mt_rand(0, count($writes) - 1)], range(1, mt_rand(1, $most)));

        return [implode(' + ', $names), function () use ($names, $writes) {
            foreach ($names as $name) {
                try {
                    $writes[$name]();
                } catch (Throwable) {
                }
            }
        }];
    }

    protected function runTool(Closure $write): mixed
    {
        Script::$run = $write;

        return UndoableServer::tool(Script::class);
    }
}
