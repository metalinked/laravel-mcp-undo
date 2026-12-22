<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Tag extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];
}
