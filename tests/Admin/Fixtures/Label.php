<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Illuminate\Database\Eloquent\Model;

/** A customer's own label for their sites. */
final class Label extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
