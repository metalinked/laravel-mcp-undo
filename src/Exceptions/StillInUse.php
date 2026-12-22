<?php

namespace Metalinked\McpUndo\Exceptions;

/**
 * Something still points at the record. The rest of the undo may take care of it.
 */
class StillInUse extends CannotRevert {}
