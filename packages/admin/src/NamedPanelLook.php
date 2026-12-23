<?php

declare(strict_types=1);

namespace Sunrice\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Finds a named panel's misspelled pages and addresses when the app boots,
 * instead of a blank page or a 404 for the people who open it.
 *
 * @internal
 */
final class NamedPanelLook
{
    /** @param  bool  $thoroughly  also read the bundles' files and match the addresses: in the console and with APP_DEBUG, not on every request of a live site */
    public static function check(Panel $panel, bool $thoroughly): void
    {
        foreach ($panel->lookPages() as $method => $page) {
            $bundle = Arr::first($panel->getBundles(), fn (PluginBundle $bundle): bool => Arr::first($bundle->getPages(), fn (string $prefix): bool => str_starts_with($page, $prefix)) !== null);
            if ($bundle === null) {
                throw new PanelMisconfigured("The panel \"{$panel->getId()}\" names the page \"{$page}\" in {$method}, but none of its bundles has pages there: give it one with ->bundle(PluginBundle::make(...)->pages(...)).");
            }
            if ($thoroughly && $bundle->lacksPage($page)) {
                throw new PanelMisconfigured("The panel \"{$panel->getId()}\" names the page \"{$page}\" in {$method}, but the built files of its bundle \"{$bundle->id}\" don't: check the name, or build the bundle again.");
            }
        }
        if ($thoroughly) {
            // Laravel does this after every booted callback: until then route() doesn't know a name given with ->name().
            Route::getRoutes()->refreshNameLookups();
            ['signOut' => $signOut, 'profile' => $profile] = $panel->getAccountUrls();
            self::assertLeadsSomewhere($panel, 'signOut', 'POST', $signOut);
            if ($profile !== null) {
                self::assertLeadsSomewhere($panel, 'profile', 'GET', $profile);
            }
        }
    }

    private static function assertLeadsSomewhere(Panel $panel, string $which, string $method, string $url): void
    {
        $app = url('/');
        // Another host's may be another app's. An app in a subfolder has it in its addresses, not in its routes.
        if (! str_starts_with("{$url}/", "{$app}/")) {
            return;
        }
        try {
            $found = ! Route::getRoutes()->match(Request::create(Request::create($app)->getSchemeAndHttpHost().substr($url, strlen($app)), $method))->isFallback;
        } catch (HttpExceptionInterface) {
            $found = false;
        }
        if (! $found) {
            throw new PanelMisconfigured("accountUrls() of the panel \"{$panel->getId()}\": no route answers {$method} {$url}, its {$which}.");
        }
    }
}
