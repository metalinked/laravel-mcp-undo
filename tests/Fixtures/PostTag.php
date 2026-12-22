<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\Pivot;

class PostTag extends Pivot
{
    public $incrementing = true;

    protected $casts = ['options' => 'array'];
}
