<?php

namespace Metalinked\McpUndo\Contracts;

use Metalinked\McpUndo\Models\Change;

/**
 * For models whose changes sometimes cannot be taken back: an email already sent, a
 * scheduled job that already ran.
 */
interface BlocksRevert
{
    /**
     * Why the change cannot be undone now, or null if it can.
     */
    public function revertBlockedReason(Change $change): ?string;
}
