<?php

namespace Metalinked\McpUndo\Check;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

/**
 * Writes in each of the ways that the package has to recognise.
 */
#[Name('check')]
class CheckTool extends Tool
{
    public function handle(): Response
    {
        $record = CheckRecord::query()->findOrFail(1);
        $record->update(['name' => 'changed']);
        CheckRecord::query()->create(['name' => 'new']);
        CheckRecord::query()->whereKey(2)->update(['name' => 'changed']);
        CheckRecord::query()->whereKey(3)->delete();

        $table = $record->getConnection()->table($record->getTable());
        (clone $table)->insert([['name' => 'new'], ['name' => 'new']]);
        (clone $table)->upsert([['id' => 4, 'name' => 'changed']], ['id'], ['name']);
        $record->getConnection()->update("update {$record->getTable()} set name = ? where id = ?", ['changed', 5]);

        return Response::text('ok');
    }
}
