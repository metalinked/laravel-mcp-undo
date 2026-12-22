<?php

namespace Metalinked\McpUndo\Check;

use Illuminate\Database\Eloquent\Model;

/**
 * A record of the throwaway database in memory that mcp-undo:check writes to.
 */
class CheckRecord extends Model
{
    public const CONNECTION = 'mcp-undo-check';

    protected $connection = self::CONNECTION;

    protected $table = 'records';

    protected $guarded = [];

    public $timestamps = false;
}
