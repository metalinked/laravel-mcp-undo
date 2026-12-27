<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

// A cast that hides part of what the column holds
class RoundedPost extends Model
{
    protected $table = 'posts';

    protected $guarded = [];

    protected $casts = ['price' => 'integer', 'views' => 'boolean'];
}
