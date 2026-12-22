<?php

namespace Metalinked\McpUndo\Tests\Hard;

use Metalinked\McpUndo\Facades\McpUndo;
use Metalinked\McpUndo\Models\Change;

class RandomMixTest extends HardTestCase
{
    public function test_any_mix_of_writes_goes_back_to_how_it_was(): void
    {
        $seed = $this->firstSeed();
        $end = microtime(true) + $this->seconds();

        do {
            mt_srand(++$seed);
            $this->freshDatabase();
            $before = $this->picture();
            [$names, $write] = $this->mix(5);

            $this->runTool($write);

            if ($change = Change::first()) {
                McpUndo::revert($change);
            }

            $this->assertEquals($before, $this->picture(), 'HARD_SEED='.($seed - 1).": $names");
        } while (microtime(true) < $end);
    }
}
