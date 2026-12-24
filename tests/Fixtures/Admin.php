<?php

namespace NarimanGardi\DisposableGuard\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** Dashboard account whose name lives in "name". */
class Admin extends Authenticatable
{
    protected $table = 'dg_test_admins';

    protected $guarded = [];

    public $timestamps = false;
}
