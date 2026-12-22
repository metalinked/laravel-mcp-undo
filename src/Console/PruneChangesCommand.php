<?php

namespace Metalinked\McpUndo\Console;

use Illuminate\Console\Command;
use Metalinked\McpUndo\Models\Change;

class PruneChangesCommand extends Command
{
    protected $signature = 'mcp-undo:prune {--days= : Defaults to keep_days in the config}';

    protected $description = 'Delete the logged changes that are too old';

    public function handle(): int
    {
        $days = $this->option('days') ?? config('mcp-undo.keep_days');

        if ($days === null) {
            $this->components->info('Changes are kept forever (keep_days is null).');

            return self::SUCCESS;
        }

        if (! ctype_digit((string) $days) || (int) $days < 1) {
            $this->components->error('The days must be a whole number, 1 or more.');

            return self::FAILURE;
        }

        $total = 0;

        while ($deleted = Change::prune((int) $days, 1000)) {
            $total += $deleted;
        }

        $this->components->info("Deleted {$total} changes older than {$days} days.");

        return self::SUCCESS;
    }
}
