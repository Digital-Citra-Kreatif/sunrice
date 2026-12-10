<?php

declare(strict_types=1);

namespace Sunrice\Admin\Ai;

use BackedEnum;
use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Settings\UpdateSettings;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\Forms\Code;
use Sunrice\Admin\Settings\RegisteredSettings;
use Throwable;

/**
 * Backups of the code AI agents change (templates, code settings), taken
 * before the change; an agent undoes one with the code_backups tool.
 *
 * The convention: storage/app/ai-backups/ (private), one folder per
 * change named `{YYYYMMDD-HHMMSS}-{tool}-{6 random characters}` (UTC),
 * e.g. `20261210-152233-cms_write_template-k3x9qa`. Inside it, a file
 * keeps its path from the project root
 * (`resources/views/cms/pages/landing.blade.php`), so restoring is copying
 * it back; a code setting is `settings/{section}/{key}.{html|css|js|json|txt}`.
 * `manifest.json` says when (UTC), who (user and access token), which tool,
 * and per file its path, action (changed, deleted or created), the sha256
 * and size of the version kept (null when the change created the file).
 * Backups are never deleted automatically.
 *
 *     $folder = app(CodeBackups::class)->backup('my_tool', [
 *         ['path' => CodeBackups::relative($file), 'action' => 'changed', 'before' => File::get($file)],
 *     ]); // throws CodeBackupFailed: then don't make the change
 *
 * Plugins that let agents change files say where code_backups may put
 * them back, and who may, with restorable().
 *
 * @phpstan-type BackupFile array{path: string, action: string, sha256: string|null, size: int|null}
 * @phpstan-type Backup array{id: string, folder: string, time: string|null, tool: string|null, user: array{id: mixed, email: mixed}|null, token: array{id: mixed, name: mixed}|null, restores: string|null, files: list<BackupFile>}
 *
 * @api
 */
final class CodeBackups
{
    /** Where backups live, under storage/. */
    public const DIRECTORY = 'app/ai-backups';

    public const ACTIONS = ['changed', 'deleted', 'created'];

    /** Code settings' backups: settings/{section}/{key}.{ext}. */
    public const SETTINGS = 'settings/';

    private const NAME = '/^\d{8}-\d{6}-[a-z0-9_]{1,64}-[a-z0-9]{6}$/';

    /** @var list<array{directory: Closure(): string, allows: Closure(Authorizable): bool, check: Closure(string): ?string|null, restored: Closure(string, string): void|null}> */
    private array $locations = [];

    /** The absolute path of the backups' directory. */
    public function directory(): string
    {
        return storage_path(self::DIRECTORY);
    }

    /** A file's path from the project root ("resources/views/…"). */
    public static function relative(string $absolute): string
    {
        $absolute = str_replace('\\', '/', $absolute);
        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';

        return str_starts_with($absolute, $base) ? substr($absolute, strlen($base)) : ltrim($absolute, '/');
    }

    /** Where a code setting goes in a backup: settings/{section}/{key}.{ext} (by the code field's language). */
    public static function settingPath(string $section, string $key, string $language = 'plain'): string
    {
        $extension = ['html' => 'html', 'css' => 'css', 'javascript' => 'js', 'json' => 'json'][$language] ?? 'txt';

        return self::SETTINGS."{$section}/{$key}.{$extension}";
    }

    /**
     * Lets code_backups put files back under `$directory` (absolute, or a
     * closure giving it): `$allows($user)` says who may (the permission
     * the change itself needs), `$check($contents)` refuses content with a
     * message (a syntax check), `$restored($relative, $action)` runs after
     * each file is put back ("restored") or removed again ("removed",
     * when the change had created it).
     *
     * @param  Closure(): string|string  $directory
     * @param  Closure(Authorizable): bool  $allows
     * @param  (Closure(string): ?string)|null  $check
     * @param  (Closure(string, string): void)|null  $restored
     */
    public function restorable(Closure|string $directory, Closure $allows, ?Closure $check = null, ?Closure $restored = null): void
    {
        $this->locations[] = [
            'directory' => is_string($directory) ? fn (): string => $directory : $directory,
            'allows' => $allows,
            'check' => $check,
            'restored' => $restored,
        ];
    }

    /**
     * Backs up what a change replaces, before it happens. Throws
     * CodeBackupFailed when it can't: then the change must not happen.
     *
     * @param  list<array{path: string, action: string, before: string|null}>  $files  `before`: the content now (null when the change creates the file)
     * @param  array<string, mixed>  $extra  more for the manifest
     * @return string the folder, from the project root ("storage/app/ai-backups/…")
     */
    public function backup(string $tool, array $files, array $extra = []): string
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/', $tool) !== 1 || $files === []) {
            throw new CodeBackupFailed('Not changed: a backup needs a tool name and the files.');
        }
        $entries = [];
        foreach ($files as $file) {
            $path = self::cleanPath($file['path']);
            if ($path === null || ! in_array($file['action'], self::ACTIONS, true) || ($file['before'] === null) !== ($file['action'] === 'created')) {
                throw new CodeBackupFailed("Not changed: \"{$file['path']}\" can't be backed up.");
            }
            $entries[] = ['path' => $path, 'action' => $file['action'], 'before' => $file['before']];
        }

        try {
            File::ensureDirectoryExists($this->directory(), 0750);
            do {
                $name = now()->utc()->format('Ymd-His')."-{$tool}-".self::random();
                $folder = $this->directory().'/'.$name;
            } while (file_exists($folder));
            if (! @mkdir($folder, 0750)) {
                throw new CodeBackupFailed('the folder couldn\'t be made');
            }
            $manifest = [];
            foreach ($entries as $entry) {
                if ($entry['before'] !== null) {
                    $target = $folder.'/'.$entry['path'];
                    File::ensureDirectoryExists(dirname($target), 0750);
                    if (file_put_contents($target, $entry['before']) !== strlen($entry['before']) || hash_file('sha256', $target) !== hash('sha256', $entry['before'])) {
                        throw new CodeBackupFailed("{$entry['path']} wasn't written");
                    }
                }
                $manifest[] = [
                    'path' => $entry['path'],
                    'action' => $entry['action'],
                    'sha256' => $entry['before'] === null ? null : hash('sha256', $entry['before']),
                    'size' => $entry['before'] === null ? null : strlen($entry['before']),
                ];
            }
            $json = json_encode(['time' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'), ...self::who(), 'tool' => $tool, ...$extra, 'files' => $manifest], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($folder.'/manifest.json', $json) !== strlen($json)) {
                throw new CodeBackupFailed('the manifest wasn\'t written');
            }
        } catch (Throwable $e) {
            throw new CodeBackupFailed('Not changed: the backup couldn\'t be written ('.($e instanceof CodeBackupFailed ? $e->getMessage() : 'storage isn\'t writable').'). Nothing was changed.', 0, $e);
        }

        return self::relative($folder);
    }

    /**
     * The backups `$user` may see (every file one they may restore), newest first.
     *
     * @return list<Backup>
     */
    public function visibleTo(Authorizable $user): array
    {
        if (! is_dir($this->directory())) {
            return [];
        }
        $names = array_filter(scandir($this->directory()) ?: [], fn (string $name): bool => preg_match(self::NAME, $name) === 1);
        rsort($names);
        $backups = [];
        foreach ($names as $name) {
            $backup = $this->find($name);
            if ($backup !== null && $this->visible($user, $backup)) {
                $backups[] = $backup;
            }
        }
        // Several in one second: the manifest's time (to the microsecond) orders them.
        usort($backups, fn (array $a, array $b): int => [$b['time'] ?? '', $b['id']] <=> [$a['time'] ?? '', $a['id']]);

        return $backups;
    }

    /**
     * One backup's manifest, with its "id" and "folder", if it exists.
     *
     * @return Backup|null
     */
    public function find(string $id): ?array
    {
        if (preg_match(self::NAME, $id) !== 1 || ! is_file($this->directory()."/{$id}/manifest.json")) {
            return null;
        }
        $manifest = json_decode((string) file_get_contents($this->directory()."/{$id}/manifest.json"), true);
        if (! is_array($manifest) || ! is_array($manifest['files'] ?? null)) {
            return null;
        }
        $files = [];
        foreach ($manifest['files'] as $file) {
            $path = is_array($file) && is_string($file['path'] ?? null) ? self::cleanPath($file['path']) : null;
            if ($path === null || ! in_array($file['action'] ?? null, self::ACTIONS, true)) {
                return null;
            }
            $files[] = ['path' => $path, 'action' => (string) $file['action'], 'sha256' => is_string($file['sha256'] ?? null) ? $file['sha256'] : null, 'size' => is_int($file['size'] ?? null) ? $file['size'] : null];
        }

        $string = fn (string $key): ?string => is_string($manifest[$key] ?? null) ? $manifest[$key] : null;
        $user = is_array($manifest['user'] ?? null) ? $manifest['user'] : null;
        $token = is_array($manifest['token'] ?? null) ? $manifest['token'] : null;

        return [
            'id' => $id,
            'folder' => self::relative($this->directory()."/{$id}"),
            'time' => $string('time'),
            'tool' => $string('tool'),
            'user' => $user === null ? null : ['id' => $user['id'] ?? null, 'email' => $user['email'] ?? null],
            'token' => $token === null ? null : ['id' => $token['id'] ?? null, 'name' => $token['name'] ?? null],
            'restores' => $string('restores'),
            'files' => $files,
        ];
    }

    /** A backed-up file's content (null: none kept, the change created it). */
    public function stored(string $id, string $path): ?string
    {
        $path = self::cleanPath($path);
        $file = $this->directory()."/{$id}/{$path}";

        return $path !== null && preg_match(self::NAME, $id) === 1 && is_file($file) ? (string) file_get_contents($file) : null;
    }

    /**
     * Whether `$user` may see this backup: they may restore every file in
     * it. A read-only access token's user sees what the user may restore.
     *
     * @param  array{files: list<array{path: string}>}  $backup
     */
    public function visible(Authorizable $user, array $backup): bool
    {
        $scope = app(TokenScope::class);
        $token = $scope->token;
        $scope->token = null;
        try {
            foreach ($backup['files'] as $file) {
                if (! $this->allows($user, $file['path'])) {
                    return false;
                }
            }

            return $backup['files'] !== [];
        } finally {
            $scope->token = $token;
        }
    }

    /** Whether `$user` may put this file back (as the change it reverts would need). */
    public function allows(Authorizable $user, string $path): bool
    {
        if (str_starts_with($path, self::SETTINGS)) {
            $setting = $this->setting($path);

            return $setting !== null && $setting[0]->allows($user);
        }
        $location = $this->location($path);

        return $location !== null && ($location['allows'])($user) === true;
    }

    /**
     * Puts a backup's files back as they were before its change, after
     * backing up the current versions (tool "code_backups"). Nothing is
     * changed when a file may not be restored or fails its check.
     *
     * @return array{restored: list<string>, removed: list<string>, backup: string}
     *
     * @throws CodeBackupFailed
     */
    public function restore(string $id, Authorizable $user): array
    {
        $backup = $this->find($id);
        if ($backup === null) {
            throw new CodeBackupFailed('No such backup. "list" shows them.');
        }
        $plan = [];
        foreach ($backup['files'] as $file) {
            if (! $this->allows($user, $file['path'])) {
                throw new CodeBackupFailed("Nothing restored: you may not change {$file['path']}.");
            }
            $contents = $file['action'] === 'created' ? null : $this->stored($id, $file['path']);
            if ($file['action'] !== 'created' && ($contents === null || ($file['sha256'] !== null && hash('sha256', $contents) !== $file['sha256']))) {
                throw new CodeBackupFailed("Nothing restored: the backup's copy of {$file['path']} is missing or changed.");
            }
            if (str_starts_with($file['path'], self::SETTINGS)) {
                $setting = $this->setting($file['path']);
                if ($setting === null || $contents === null) {
                    throw new CodeBackupFailed("Nothing restored: {$file['path']} can't be put back.");
                }
                $current = $setting[0]->load()->toArray()[$setting[1]] ?? '';
                $plan[] = ['path' => $file['path'], 'contents' => $contents, 'current' => is_string($current) ? $current : '', 'setting' => $setting];

                continue;
            }
            $location = $this->location($file['path']);
            $absolute = base_path($file['path']);
            if ($location === null || ! $this->inside($absolute, ($location['directory'])())) {
                throw new CodeBackupFailed("Nothing restored: {$file['path']} can't be put back.");
            }
            $error = $contents !== null && $location['check'] !== null ? ($location['check'])($contents) : null;
            if ($error !== null) {
                throw new CodeBackupFailed("Nothing restored: {$file['path']} fails its check: {$error}");
            }
            $plan[] = ['path' => $file['path'], 'contents' => $contents, 'current' => is_file($absolute) ? (string) file_get_contents($absolute) : null, 'location' => $location];
        }

        $folder = $this->backup('code_backups', array_map(fn (array $step): array => [
            'path' => $step['path'],
            'action' => $step['current'] === null ? 'created' : ($step['contents'] === null ? 'deleted' : 'changed'),
            'before' => $step['current'],
        ], $plan), ['restores' => $id]);

        $restored = $removed = [];
        foreach ($plan as $step) {
            if (isset($step['setting'])) {
                [$section, $key] = $step['setting'];
                try {
                    app(UpdateSettings::class)->handle($section, [...self::settingsInput($section), $key => $step['contents']]);
                } catch (ValidationException $e) {
                    throw new CodeBackupFailed("{$step['path']} wasn't restored: ".implode(' ', array_filter($e->validator->errors()->all(), 'is_string'))." The files before it were. Current versions: {$folder}.");
                }
                $restored[] = $step['path'];

                continue;
            }
            $absolute = base_path($step['path']);
            if ($step['contents'] === null) {
                File::delete($absolute);
                $removed[] = $step['path'];
            } else {
                File::ensureDirectoryExists(dirname($absolute));
                File::put($absolute, $step['contents']);
                $restored[] = $step['path'];
            }
            if (isset($step['location']['restored'])) {
                ($step['location']['restored'])($step['path'], $step['contents'] === null ? 'removed' : 'restored');
            }
        }

        return ['restored' => $restored, 'removed' => $removed, 'backup' => $folder];
    }

    /**
     * A settings section's values as form input (enums as their values,
     * secrets empty so they keep theirs), for a change of only some.
     *
     * @return array<string, mixed>
     */
    public static function settingsInput(RegisteredSettings $section): array
    {
        $input = [];
        foreach ($section->load()->toArray() as $name => $value) {
            $input[$name] = $value instanceof BackedEnum ? $value->value : $value;
        }
        foreach ($section->fields() as $field) {
            if ($field->keepsValueWhenEmpty()) {
                $input[$field->name] = null;
            }
        }

        return $input;
    }

    /** @return array{0: RegisteredSettings, 1: string}|null the section and the code field's key */
    private function setting(string $path): ?array
    {
        if (preg_match('#^settings/([a-z0-9_.-]+)/([A-Za-z0-9_]+)\.(html|css|js|json|txt)$#', $path, $m) !== 1) {
            return null;
        }
        $section = app(Panel::class)->settingsForAgents()[$m[1]] ?? null;
        if ($section === null) {
            return null;
        }
        foreach ($section->fields() as $field) {
            if ($field instanceof Code && $field->name === $m[2] && self::settingPath($m[1], $m[2], $field->getLanguage()) === $path) {
                return [$section, $m[2]];
            }
        }

        return null;
    }

    /** @return array{directory: Closure(): string, allows: Closure(Authorizable): bool, check: Closure(string): ?string|null, restored: Closure(string, string): void|null}|null */
    private function location(string $path): ?array
    {
        foreach ($this->locations as $location) {
            if ($this->inside(base_path($path), ($location['directory'])())) {
                return $location;
            }
        }

        return null;
    }

    /** Whether a file is under the directory, links resolved for what exists. */
    private function inside(string $file, string $directory): bool
    {
        $root = realpath($directory);
        if ($root === false) {
            return false;
        }
        $dir = dirname($file);
        while (! is_dir($dir) && $dir !== dirname($dir)) {
            $dir = dirname($dir);
        }
        $real = realpath(is_file($file) ? $file : $dir);

        return $real !== false && str_starts_with($real.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR)
            && str_starts_with(str_replace('\\', '/', $file), rtrim(str_replace('\\', '/', $directory), '/').'/');
    }

    /** A plain relative path: no "..", no hidden parts, no backslashes. */
    private static function cleanPath(string $path): ?string
    {
        $path = ltrim($path, '/');

        return preg_match('#^([A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*$#', $path) === 1 && ! str_contains($path, '..') && strlen($path) <= 300 ? $path : null;
    }

    /** @return array{user: array{id: mixed, email: mixed}|null, token: array{id: int, name: string}|null} */
    private static function who(): array
    {
        $user = auth(app(Panel::class)->getGuard())->user();
        $token = app(TokenScope::class)->token;

        return [
            'user' => $user instanceof Model ? ['id' => $user->getKey(), 'email' => $user->getAttribute('email')] : null,
            'token' => $token === null ? null : ['id' => $token->id, 'name' => $token->name],
        ];
    }

    private static function random(): string
    {
        $characters = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $random = '';
        for ($i = 0; $i < 6; $i++) {
            $random .= $characters[random_int(0, 35)];
        }

        return $random;
    }
}
