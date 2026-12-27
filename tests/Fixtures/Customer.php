<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

// Another table of users, with ids of its own
class Customer extends User
{
    protected $table = 'customers';
}
