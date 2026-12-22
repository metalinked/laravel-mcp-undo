<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Metalinked\McpUndo\Contracts\BlocksRevert;
use Metalinked\McpUndo\Models\Change;

/**
 * @property string $status
 */
class Post extends Model implements BlocksRevert
{
    use SoftDeletes;

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected $casts = ['meta' => 'array', 'featured' => 'boolean'];

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('position', 'options')->withTimestamps();
    }

    public function customTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'post_tag', 'post_id', 'tag_id')
            ->using(PostTag::class)
            ->withPivot('id', 'position', 'options');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject');
    }

    public function revertBlockedReason(Change $change): ?string
    {
        return $this->status === 'sent' ? 'the post was already sent.' : null;
    }
}
