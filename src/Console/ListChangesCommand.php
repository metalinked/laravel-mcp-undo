<?php

namespace Metalinked\McpUndo\Console;

use Illuminate\Console\Command;
use Metalinked\McpUndo\Models\Change;

class ListChangesCommand extends Command
{
    protected $signature = 'mcp-undo:list {--limit=20}';

    protected $description = 'List the latest logged changes';

    public function handle(): int
    {
        $this->table(
            ['Id', 'When', 'User', 'Tool', 'Summary', 'Undone by'],
            Change::query()->select(['id', 'created_at', 'user_id', 'tool', 'summary', 'reverted_by_id'])->latest('id')->limit((int) $this->option('limit'))->get()->toBase()->map(fn (Change $change): array => [
                $change->id,
                (string) $change->created_at,
                $change->user_id,
                $change->tool,
                $change->summary,
                $change->reverted_by_id,
            ]),
        );

        return self::SUCCESS;
    }
}
