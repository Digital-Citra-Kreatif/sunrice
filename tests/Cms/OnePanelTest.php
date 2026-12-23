<?php

declare(strict_types=1);

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Panel;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Tests\OnePanel\AppRecording;
use Sunrice\Tests\OnePanel\SeenPanels;

use function Pest\Laravel\get;

/*
 * An app with one panel, line by line as it was before the panel could have
 * company (tests/OnePanel/one-panel.txt). When a change means to add a route,
 * permission or anything else in it, record it again and review the diff:
 *
 *     RECORD=1 vendor/bin/pest tests/Cms/OnePanelTest.php
 */

/** @return list<string> the panel's and the CMS's lines, not those of Laravel, which change with its version */
function onePanelRecording(): array
{
    return array_values(array_filter(
        // The built files' versions change with every build.
        preg_replace('/\?v=[0-9a-f]+/', '?v=…', AppRecording::lines()),
        fn (string $line): bool => ! preg_match('/^(route|command|schedule|listener) /', $line) || str_contains(strtolower($line), 'sunrice'),
    ));
}

beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SeedRoles::class)->handle();
    SeenPanels::$seen = [];
});

it('is the same app as before', function () {
    $file = dirname(__DIR__).'/OnePanel/one-panel.txt';
    $recording = onePanelRecording();
    if (getenv('RECORD') === '1') {
        file_put_contents($file, implode("\n", $recording)."\n");
    }

    expect($recording)->toBe(file($file, FILE_IGNORE_NEW_LINES));
});

it('is the same app with cached routes', function () {
    $before = AppRecording::lines();
    cacheRoutes();

    expect(AppRecording::lines())->toBe($before);
});

it('has the same panel in a request, a job, a command and a mail, made once', function () {
    $panel = app(Panel::class);
    app()->afterResolving(Panel::class, fn () => throw new LogicException('Made again.'));
    Route::get('see', fn () => SeenPanels::see('request'));
    Artisan::command('see', fn () => SeenPanels::see('command'));
    Event::listen(MessageSending::class, fn () => SeenPanels::see('mail'));

    get('/admin/login')->assertOk();
    get('/see')->assertOk();
    dispatch(static fn () => SeenPanels::see('job'));
    Artisan::call('see');
    Mail::raw('Hello', fn (Message $message) => $message->to('rina@example.com'));

    expect(SeenPanels::$seen)->toBe(['request' => $panel, 'job' => $panel, 'command' => $panel, 'mail' => $panel])
        ->and(app(Panel::class))->toBe($panel);
});
