<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PostWithLatest extends Model
{
    protected $table = 'posts';

    protected $guarded = [];

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'post_id');
    }

    public function latestComment(): HasOne
    {
        return $this->hasOne(Comment::class, 'post_id')->latestOfMany();
    }
}
