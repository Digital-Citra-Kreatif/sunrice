<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

it('keeps plugin card errors close to descriptions and separate from the next field', function () {
    $url = getenv('SUNRICE_BROWSER_TEST_URL');
    if ($url === false || $url === '') {
        $this->markTestSkipped('Set SUNRICE_BROWSER_TEST_URL to a local workbench to run the browser regression.');
    }

    expect($url)->toMatch('/\Ahttp:\/\/(?:127\.0\.0\.1|localhost)(?::[0-9]+)?\z/');

    $result = Process::path(dirname(__DIR__, 2))
        ->timeout(90)
        ->env(['SUNRICE_URL' => $url])
        ->run(['node', 'tests/Browser/cms-plugin-card-errors.mjs']);

    $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
});
