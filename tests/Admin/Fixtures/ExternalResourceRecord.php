<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class ExternalResourceRecord extends Model
{
    public $timestamps = false;

    protected $connection = 'resource_fixture';

    protected $guarded = [];
}
