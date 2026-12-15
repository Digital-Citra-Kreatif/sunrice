<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A test model with a trash; its table is migrated with the admin suite (Fixtures/migrations). */
final class Note extends Model
{
    use SoftDeletes;

    protected $guarded = [];
}
