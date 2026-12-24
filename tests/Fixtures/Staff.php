<?php

namespace NarimanGardi\DisposableGuard\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** Account from another project: its name lives in "display_name". */
class Staff extends Authenticatable
{
    protected $table = 'dg_test_staff';

    protected $guarded = [];

    public $timestamps = false;
}
