<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class Keyless extends Model
{
    public $incrementing = false;

    protected $table = 'post_tag';

    protected $primaryKey = null;

    protected $guarded = [];
}
