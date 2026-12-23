<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Metalinked\McpUndo\Contracts\BlocksRevert;
use Metalinked\McpUndo\Models\Change;

// In the folder where an application has its models, and out of the autoloader of the tests
class Note extends Model implements BlocksRevert
{
    public $timestamps = false;

    protected $guarded = [];

    public function revertBlockedReason(Change $change): ?string
    {
        return $this->getAttribute('body') === 'printed' ? "note {$this->getKey()} is printed." : null;
    }
}
