<?php

declare(strict_types=1);

namespace Sunrice\Admin\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Sunrice\Admin\Assets\AdminAssets;
use Sunrice\Admin\Assets\Precompress;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Support\Paths;

/**
 * sunrice:assets — copies the panel's built JavaScript and CSS to
 * public/vendor/sunrice-admin, and each plugin bundle's that says where
 * it's published (PluginBundle::publishedFrom()) to its folder, with gzip
 * (and Brotli) copies of the scripts and stylesheets (Precompress). Run
 * it after installing or updating. Only files it published itself are ever
 * replaced or removed, each atomically; other files in those folders stay.
 * A folder that is a link to the build (a symlinked public/vendor/…) is left
 * alone: nothing is written or deleted through it.
 *
 * @internal
 */
final class PublishAssetsCommand extends Command
{
    protected $signature = 'sunrice:assets';

    protected $description = 'Publish the admin panel\'s and its plugins\' JavaScript and CSS to public/';

    /** The list of files this command published into a folder (to remove only those once the build drops them). */
    public const MANIFEST = '.sunrice-assets.json';

    public function handle(Filesystem $files): int
    {
        $source = AdminAssets::distPath();
        if (! is_file($source.'/manifest.json')) {
            $this->components->error("The panel's assets aren't built ({$source} has no manifest.json).");

            return self::FAILURE;
        }

        $published = [...($this->publish($files, 'Sunrice', $source, public_path(AdminAssets::BUILD_DIRECTORY)) ?? [])];
        foreach (app()->bound(Panel::class) ? Panels::bundles() : [] as $bundle) {
            $from = $bundle->sourcePath();
            $to = $bundle->publishedPath();
            if ($from === null || $to === null) {
                continue;
            }
            if (! is_dir($from)) {
                $this->components->warn("{$bundle->displayName()}: its build ({$from}) isn't there, so nothing was published.");

                continue;
            }
            $published = [...$published, ...($this->publish($files, $bundle->displayName(), $from, $to) ?? [])];
        }
        // Compressed copies for the web server, of what was copied (never into a package's own build, nor of others' files).
        Precompress::files($published);

        return self::SUCCESS;
    }

    /**
     * Copies the build into the folder, file by file, each one written beside its place and renamed over it
     * (atomic: a page loading meanwhile gets the old file or the new one, never half of one). Only what this
     * command published before (listed in the folder's MANIFEST) and the build no longer has is removed:
     * other files in the folder, such as another package's assets published next to these, are never
     * touched. The folder used to be deleted and copied again, which took other packages' files with it
     * (Sunrice Commerce's storefront theme under public/vendor/commerce) and left pages unstyled meanwhile.
     *
     * @return list<string>|null the files written (to compress), or null when the folder was left alone
     */
    private function publish(Filesystem $files, string $name, string $source, string $target): ?array
    {
        $shown = self::shown($target);
        $realSource = realpath($source);
        $realTarget = realpath($target);
        if (is_link($target) || ($realSource !== false && $realTarget !== false && $realSource === $realTarget)) {
            $this->components->info("{$name}: {$shown} is a link to the package's build, so it's up to date already and was left as it is.");

            return null;
        }
        if ($realSource !== false && $realTarget !== false && Paths::inside($realSource, $realTarget)) {
            $this->components->error("{$name}: {$shown} holds the package's build ({$source}), so it wasn't replaced. Publish it to a folder of its own.");

            return null;
        }

        $build = [];
        foreach ($files->allFiles($source, true) as $file) {
            $build[] = str_replace('\\', '/', $file->getRelativePathname());
        }
        $files->ensureDirectoryExists($target);
        $written = [];
        foreach ($build as $relative) {
            $from = $source.'/'.$relative;
            $to = $target.'/'.$relative;
            if (is_file($to) && filesize($to) === filesize($from) && hash_file('xxh128', $to) === hash_file('xxh128', $from)) {
                continue;
            }
            $files->ensureDirectoryExists(dirname($to));
            $temporary = dirname($to).'/.'.basename($to).'.'.bin2hex(random_bytes(4)).'.tmp';
            if (! copy($from, $temporary) || ! rename($temporary, $to)) {
                @unlink($temporary);
                $this->components->error("{$name}: couldn't write {$shown}/{$relative}.");

                continue;
            }
            $written[] = $to;
        }

        // What an earlier run published and this build doesn't have any more (old hashed chunks), with its compressed copies.
        $removed = 0;
        foreach (array_diff(self::manifest($target), $build) as $gone) {
            if (str_contains('/'.$gone.'/', '/../')) {
                continue;
            }
            foreach (['', '.gz', '.br'] as $suffix) {
                if (is_file($target.'/'.$gone.$suffix) && unlink($target.'/'.$gone.$suffix) && $suffix === '') {
                    $removed++;
                }
            }
        }
        $manifest = $target.'/'.self::MANIFEST;
        $temporary = $manifest.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($temporary, json_encode($build, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        rename($temporary, $manifest);

        $this->components->info("Published {$name} to {$shown}. ".count($written).' file(s) changed, '.$removed.' removed.');

        return $written;
    }

    /**
     * The files an earlier run published into the folder.
     *
     * @return list<string>
     */
    private static function manifest(string $target): array
    {
        $listed = is_file($target.'/'.self::MANIFEST) ? json_decode((string) file_get_contents($target.'/'.self::MANIFEST), true) : null;

        return is_array($listed) ? array_values(array_filter($listed, is_string(...))) : [];
    }

    private static function shown(string $path): string
    {
        $inside = Paths::under($path, public_path());

        return $inside === null ? $path : rtrim('public/'.$inside, '/');
    }
}
