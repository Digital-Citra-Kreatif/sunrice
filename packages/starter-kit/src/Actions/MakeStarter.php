<?php

declare(strict_types=1);

namespace Sunrice\StarterKit\Actions;

use FilesystemIterator;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sunrice\Admin\Media\Media;
use Sunrice\Cms\Structure\MediaReference;
use Sunrice\Cms\Structure\StructureExporter;
use Sunrice\Cms\Support\Locales;
use Sunrice\StarterKit\Starter;
use Sunrice\StarterKit\StarterWriteFailed;
use Throwable;

/**
 * Makes a starter from the site as it is: its structure, content and
 * Settings → Site (StructureExporter, entries and settings included) in
 * site.json, the media files the content and settings use in media/
 * (each referred to by its file name, so another site finds the uploaded
 * copy) with their details in media.json, the templates
 * (resources/views/cms and errors), the public folders named, and the
 * app's translation files (lang/: its own words in every language, and
 * the CMS's site words it overrides, lang/vendor/sunrice-cms; not other
 * packages' published copies). Other settings (languages, mail, keys,
 * cache) and users aren't part of a starter.
 *
 * @api
 */
final class MakeStarter
{
    /** The app's folders a starter takes, relative to resources/views and lang. */
    public const VIEWS = ['cms', 'errors'];

    /** The packages of lang/vendor/ a starter takes: the CMS's site words. Everything else in lang/ is the app's own. */
    public const LANG_VENDOR = ['sunrice-cms'];

    public function __construct(
        private readonly StructureExporter $exporter,
        private readonly Filesystem $files,
    ) {}

    /**
     * @param  list<string>  $public  folders of public/ to take ("site": its CSS, fonts and images)
     *
     * @throws InvalidArgumentException when the name or destination is invalid, or the folder isn't empty (without $force)
     * @throws StarterWriteFailed when the starter cannot be written and published
     */
    public function handle(string $name, string $directory, string $title = '', string $description = '', array $public = [], bool $force = false): Starter
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $name) !== 1) {
            throw new InvalidArgumentException('Name the starter with lowercase letters, digits and dashes (like "blog").');
        }
        $public = array_map(fn (string $folder): string => trim($folder, '/'), $public);
        foreach ($public as $folder) {
            if ($folder === '' || str_contains($folder, '..') || ! is_dir(public_path($folder))) {
                throw new InvalidArgumentException("\"{$folder}\" isn't a folder of public/.");
            }
        }
        $directory = rtrim($directory, '/');
        $existing = $this->destination($directory, $force);
        $this->assertOutsideSources($directory, $public);
        $parent = dirname($directory);
        $this->files->ensureDirectoryExists($parent);
        $stage = $parent.'/.sunrice-starter-'.Str::uuid();
        if (! $this->files->makeDirectory($stage, force: true)) {
            throw new StarterWriteFailed("Couldn't create a staging folder next to {$directory}.");
        }

        try {
            $this->build($stage, $directory, $name, $title, $description, $public);
            Starter::load($stage);
            $this->assertOutsideSources($directory, $public);
            $this->publish($stage, $directory, $existing, $force);
        } finally {
            if (is_dir($stage)) {
                $this->files->deleteDirectory($stage);
            }
        }

        return Starter::load($directory);
    }

    /** @param list<string> $public */
    private function build(string $directory, string $destination, string $name, string $title, string $description, array $public): void
    {
        $this->assertOutsideSources($directory, $public);

        // The export keeps some maps as objects; as arrays here, to walk them (an empty one is written [], read the same on import).
        $site = json_decode(json_encode($this->exporter->export(content: true, settings: true), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $site = is_array($site) ? $site : [];
        [$site, $media] = $this->withMedia($site, $directory, realpath($destination));
        $this->writeJson("{$directory}/site.json", $site);
        if ($media !== []) {
            $this->writeJson("{$directory}/media.json", $media);
        }
        foreach (self::VIEWS as $folder) {
            $this->copyFolder(resource_path("views/{$folder}"), "{$directory}/views/{$folder}");
        }
        foreach ($public as $folder) {
            $this->copyFolder(public_path($folder), "{$directory}/public/{$folder}");
        }
        $this->copyLang("{$directory}/lang");
        $this->writeJson("{$directory}/starter.json", [
            'name' => $name,
            'title' => $title !== '' ? $title : ucfirst(str_replace('-', ' ', $name)),
            'description' => $description,
            'locales' => Locales::all(),
        ]);
    }

    /** @param list<string> $public */
    private function assertOutsideSources(string $directory, array $public): void
    {
        $path = realpath($directory);
        if ($path === false) {
            return;
        }
        $app = realpath(base_path());
        if ($app !== false && self::contains($path, $app)) {
            throw new StarterWriteFailed('Choose an output folder that does not contain the app.');
        }

        $sources = [...array_map(fn (string $folder): string => resource_path("views/{$folder}"), self::VIEWS), ...array_map(public_path(...), $public), lang_path()];
        foreach ($sources as $source) {
            $sourcePath = realpath($source);
            if ($sourcePath !== false && (self::contains($sourcePath, $path) || self::contains($path, $sourcePath))) {
                throw new StarterWriteFailed("Choose an output folder that does not overlap {$source}.");
            }
        }
    }

    private static function contains(string $directory, string $path): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $directory = strtolower(str_replace('/', '\\', $directory));
            $path = strtolower(str_replace('/', '\\', $path));
        }

        return $directory === $path || str_starts_with($path, rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }

    /** @return array{device: int, inode: int}|null */
    private function destination(string $directory, bool $force): ?array
    {
        clearstatcache(true, $directory);
        if ($directory === '' || in_array(basename($directory), ['.', '..'], true)
            || is_link($directory) || (file_exists($directory) && ! is_dir($directory))) {
            throw new InvalidArgumentException("{$directory} isn't a regular starter folder.");
        }
        if (! is_dir($directory)) {
            return null;
        }
        if (! $force && (new FilesystemIterator($directory))->valid()) {
            throw new InvalidArgumentException("{$directory} isn't empty: choose another folder, or replace it with --force.");
        }
        $stat = stat($directory);
        if ($stat === false) {
            throw new StarterWriteFailed("Couldn't inspect the starter folder {$directory}.");
        }

        return ['device' => $stat['dev'], 'inode' => $stat['ino']];
    }

    /** @param array{device: int, inode: int}|null $existing */
    private function publish(string $stage, string $directory, ?array $existing, bool $force): void
    {
        if ($this->destination($directory, $force) !== $existing) {
            throw new StarterWriteFailed("The starter folder changed while building {$directory}.");
        }
        $previous = $existing === null ? null : $stage.'-previous';
        if ($previous !== null && ! $this->files->moveDirectory($directory, $previous)) {
            throw new StarterWriteFailed("Couldn't move the previous starter folder {$directory}.");
        }
        try {
            if (! $this->files->moveDirectory($stage, $directory)) {
                throw new StarterWriteFailed("Couldn't publish the starter to {$directory}.");
            }
        } catch (Throwable $e) {
            if ($previous !== null && ! $this->files->moveDirectory($previous, $directory)) {
                throw new StarterWriteFailed("Couldn't publish the starter. The previous folder is at {$previous}.", previous: $e);
            }
            throw $e;
        }
        if ($previous !== null) {
            $this->files->deleteDirectory($previous);
        }
    }

    /**
     * The site with each media storage reference
     * made the file's name in media/, the files copied there, and their details.
     *
     * @param  array<mixed>  $site
     * @return array{0: array<mixed>, 1: array<string, array<string, mixed>>}
     */
    private function withMedia(array $site, string $directory, string|false $destination): array
    {
        $paths = [];
        array_walk_recursive($site, function (mixed $value, int|string $key) use (&$paths): void {
            if ($key === 'media' && is_string($value) && ($media = MediaReference::parse($value)) !== null) {
                $paths[$value] = $media['path'];
            }
        });
        $names = [];
        $details = [];
        // Not files in the trash: they're offline (and the site doesn't show them).
        foreach (Media::query()->whereIn('path', array_values(array_unique($paths)))->orderBy('id')->get() as $media) {
            $key = MediaReference::key($media);
            if (! isset($paths[$key])) {
                continue;
            }
            $disk = Storage::disk($media->disk);
            if (! $disk->exists($media->path)) {
                continue;
            }
            if ($destination !== false && $disk instanceof LocalFilesystemAdapter) {
                $path = $disk->path($media->path);
                $source = realpath($path);
                if (self::contains($destination, $path) || ($source !== false && self::contains($destination, $source))) {
                    throw new StarterWriteFailed("Choose an output folder that does not contain the media file {$media->filename}.");
                }
            }
            $bytes = $disk->get($media->path);
            if ($bytes === null) {
                throw new StarterWriteFailed("Couldn't read the media file {$media->filename}.");
            }
            // Its name as uploaded ("pool.jpg"), unless another file has it.
            $name = basename($media->filename) !== '' && ! in_array(basename($media->filename), $names, true) ? basename($media->filename) : basename($media->path);
            $stem = pathinfo($name, PATHINFO_FILENAME);
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $extension = $extension === '' ? '' : '.'.$extension;
            for ($suffix = 2; isset($details[$name]); $suffix++) {
                $name = $stem.'-'.$suffix.$extension;
            }
            $this->files->ensureDirectoryExists("{$directory}/media");
            $this->writeFile("{$directory}/media/{$name}", $bytes);
            $names[$key] = $name;
            $details[$name] = array_filter([
                'title' => $media->title,
                'alt' => $media->alt,
                'caption' => $media->caption,
                'translations' => $media->translations ?: null,
            ], fn (mixed $value): bool => $value !== null && $value !== '');
        }

        return [self::renamed($site, $names), $details];
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string>  $names  storage reference => file name in media/
     * @return array<mixed>
     */
    private static function renamed(array $data, array $names): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = count($value) === 1 && is_string($value['media'] ?? null) && isset($names[$value['media']])
                    ? ['media' => $names[$value['media']]]
                    : self::renamed($value, $names);
            }
        }

        return $data;
    }

    private function copyFolder(string $from, string $to): void
    {
        if (is_dir($from)) {
            if (! $this->files->copyDirectory($from, $to)) {
                throw new StarterWriteFailed("Couldn't copy starter files from {$from}.");
            }
            foreach ($this->files->allFiles($from, true) as $file) {
                $this->verifyCopy($file->getPathname(), "{$to}/{$file->getRelativePathname()}");
            }
        }
    }

    /** The app's lang/ files, without other packages' published copies (lang/vendor/<package> but LANG_VENDOR). */
    private function copyLang(string $to): void
    {
        if (! is_dir(lang_path())) {
            return;
        }
        foreach ($this->files->allFiles(lang_path(), true) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            $parts = explode('/', $relative);
            if ($parts[0] === 'vendor' && ! in_array($parts[1] ?? '', self::LANG_VENDOR, true)) {
                continue;
            }
            $this->files->ensureDirectoryExists(dirname("{$to}/{$relative}"));
            if (! $this->files->copy($file->getPathname(), "{$to}/{$relative}")) {
                throw new StarterWriteFailed("Couldn't copy the translation file {$relative}.");
            }
            $this->verifyCopy($file->getPathname(), "{$to}/{$relative}");
        }
    }

    /** @param  array<mixed>  $data */
    private function writeJson(string $file, array $data): void
    {
        $this->writeFile($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    }

    private function writeFile(string $file, string $bytes): void
    {
        if ($this->files->put($file, $bytes) !== strlen($bytes) || @hash_file('sha256', $file) !== hash('sha256', $bytes)) {
            throw new StarterWriteFailed("Couldn't verify the starter file {$file}.");
        }
    }

    private function verifyCopy(string $source, string $file): void
    {
        $checksum = @hash_file('sha256', $source);
        if ($checksum === false || @hash_file('sha256', $file) !== $checksum) {
            throw new StarterWriteFailed("Couldn't verify the copied starter file {$file}.");
        }
    }
}
