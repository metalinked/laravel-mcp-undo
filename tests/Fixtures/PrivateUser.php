<?php

namespace Metalinked\McpUndo\Tests\Fixtures;

class PrivateUser extends User
{
    protected $table = 'users';

    protected $hidden = ['name'];
}
