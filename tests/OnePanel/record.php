<?php

declare(strict_types=1);

/*
 * Records an app before and after a change to the panel (see AppRecording).
 * From the app's folder:
 *
 *     php path/to/sunrice/tests/OnePanel/record.php > before.txt
 */

use Illuminate\Contracts\Console\Kernel;
use Sunrice\Tests\OnePanel\AppRecording;

require getcwd().'/vendor/autoload.php';
require __DIR__.'/AppRecording.php';

$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

echo implode(PHP_EOL, AppRecording::lines()).PHP_EOL;
