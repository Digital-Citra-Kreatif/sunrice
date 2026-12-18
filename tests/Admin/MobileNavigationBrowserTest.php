<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;

// Use a seeded workbench and the Playwright setup described in tests/Browser/smoke.mjs.
// Set SUNRICE_BROWSER_TEST_URL=http://127.0.0.1:8000 to enable this browser test.
it('runs the mobile sidebar browser scenario :dataset', function (string $scenario): void {
    $url = getenv('SUNRICE_BROWSER_TEST_URL');
    if ($url === false || $url === '') {
        $this->markTestSkipped('Set SUNRICE_BROWSER_TEST_URL to a local workbench to run the browser regression.');
    }

    expect($url)->toMatch('/\Ahttp:\/\/(?:127\.0\.0\.1|localhost)(?::[0-9]+)?\/?\z/');

    $result = Process::path(dirname(__DIR__, 2))
        ->timeout(90)
        ->env([
            'SUNRICE_URL' => $url,
            'SMOKE_ONLY' => $scenario,
            'SMOKE_VIEWPORTS' => 'mobile',
            'SMOKE_SCHEMES' => 'light,dark',
            'SMOKE_WORKBENCH_LOGIN' => '1',
        ])
        ->run(['node', 'tests/Browser/smoke.mjs']);

    $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
    expect($result->output())->toContain('OK: 2 page views');
})->with([
    'return focus after Escape' => ['mobile-nav'],
    'open from the edge of the touch target' => ['sidebar-touch'],
]);
