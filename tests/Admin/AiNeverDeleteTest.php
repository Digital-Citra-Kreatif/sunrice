<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Ai\CodeBackupFailed;
use Sunrice\Admin\Ai\CodeBackups;
use Sunrice\Admin\Ai\Tools\RunCommand;
use Sunrice\Admin\Panel;
use Sunrice\Tests\Admin\Fixtures\ForcefulNoteResource;
use Sunrice\Tests\Admin\Fixtures\Note;
use Sunrice\Tests\Admin\Fixtures\NoteResource;
use Sunrice\Tests\Admin\Fixtures\SnippetSettings;
use Sunrice\Tests\Admin\Fixtures\TestPlugin;
use Workbench\App\Models\User;

/*
 * AI agents never delete permanently, and code they change is backed up
 * first (storage/app/ai-backups), restorable with code_backups.
 */

beforeEach(function () {
    Note::createTable();
    usePanel(fn (Panel $panel) => $panel->plugin(new TestPlugin('desk', register: fn (Panel $p) => $p
        ->resources(NoteResource::class, ForcefulNoteResource::class)->settings(SnippetSettings::class))));
    app(SyncPermissions::class)->handle();
    Role::findOrCreate('agent', 'web')->givePermissionTo([
        Panel::ACCESS, 'sunrice.ai.connect', 'desk.notes.view', 'desk.notes.delete', 'desk.forceful-notes.view', 'desk.forceful-notes.delete',
        'sunrice.ai.run-commands',
    ]);
    $this->user = User::query()->create(['name' => 'Rina', 'email' => 'rina@example.com', 'password' => 'x'])->assignRole('agent');
    [, $this->token] = AiToken::issue((string) $this->user->id, 'Claude');
    $this->storage = storage_path();
    app()->useStoragePath(base_path('storage/ai-never-delete-'.uniqid())); // its own backups, also in parallel runs
});

afterEach(function () {
    File::deleteDirectory(storage_path());
    app()->useStoragePath($this->storage);
});

function agentTool(string $token, string $tool, array $arguments = []): array|string
{
    $response = test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], ['Authorization' => "Bearer {$token}"]);
    $text = $response->json('result.content.0.text') ?? $response->json('error.message');

    return $response->json('result.isError') === true || $response->json('error') !== null ? (string) $text : json_decode((string) $text, true);
}

it('moves records to the trash only, and refuses a resource whose delete is permanent', function () {
    $note = Note::query()->create(['title' => 'Groceries']);
    expect(agentTool($this->token, 'delete_record', ['resource' => 'notes', 'id' => (string) $note->id]))
        ->toBe(['trashed' => true, 'title' => 'Groceries', 'note' => 'In the trash: it can be restored.'])
        ->and(Note::withTrashed()->find($note->id)?->trashed())->toBeTrue();

    // The model has a trash, but this resource deletes for good: refused, nothing lost.
    $other = Note::query()->create(['title' => 'Plans']);
    expect(agentTool($this->token, 'delete_record', ['resource' => 'forceful-notes', 'id' => (string) $other->id]))
        ->toBe('AI agents never delete permanently, so nothing was deleted. A person can delete it in the admin.')
        ->and(Note::query()->find($other->id))->not->toBeNull();
});

it('refuses commands that remove stored data for good, even when the site allows them', function () {
    config(['sunrice-admin.ai.commands' => ['sunrice:activity-prune', 'sunrice:optimize-images', 'view:clear', 'cache:clear']]);

    expect(array_column(agentTool($this->token, 'run_command', ['command' => 'list'])['commands'], 'command'))->toBe(['sunrice:optimize-images', 'view:clear', 'cache:clear'])
        ->and(agentTool($this->token, 'run_command', ['command' => 'sunrice:activity-prune']))->toContain('AI agents never delete permanently')
        ->and(agentTool($this->token, 'run_command', ['command' => 'sunrice:optimize-images', 'options' => ['--no-backup' => true]]))->toContain('AI agents never delete permanently')
        ->and(agentTool($this->token, 'run_command', ['command' => 'cache:clear'])['exit_code'])->toBe(0);

    expect(RunCommand::deletes('commerce:prune'))->toBeTrue()
        ->and(RunCommand::deletes('sunrice:orphans'))->toBeFalse()
        ->and(RunCommand::deletes('sunrice:orphans', ['--purge']))->toBeTrue()
        ->and(RunCommand::deletes('sunrice:demo-content', ['fresh']))->toBeTrue()
        ->and(RunCommand::deletes('shop:purge-carts'))->toBeTrue()
        ->and(RunCommand::deletes('model:prune'))->toBeTrue()
        ->and(RunCommand::deletes('queue:flush'))->toBeTrue()
        ->and(RunCommand::deletes('cache:forget'))->toBeFalse()
        ->and(RunCommand::deletes('optimize:clear'))->toBeFalse()
        ->and(RunCommand::deletes('sunrice:optimize-images'))->toBeFalse();
    config(['sunrice-admin.media.optimize.backup' => false]);
    expect(RunCommand::deletes('sunrice:optimize-images'))->toBeTrue()
        ->and(RunCommand::deletes('sunrice:optimize-images', ['--dry-run']))->toBeFalse();
});

it('backs up code settings before they change, and restores them', function () {
    $this->user->givePermissionTo('desk.settings.snippets');
    app(SnippetSettings::class)->fill(['head' => '<script>old()</script>', 'styles' => 'a{}'])->save();

    // Not code: no backup.
    expect(agentTool($this->token, 'update_settings', ['section' => 'snippets', 'values' => ['note' => 'Hi']]))->toBe(['saved' => true, 'changed' => ['note']]);

    $saved = agentTool($this->token, 'update_settings', ['section' => 'snippets', 'values' => ['head' => '<script>new()</script>', 'styles' => 'a{}']]);
    expect($saved)->toMatchArray(['saved' => true, 'changed' => ['head']])
        ->and($saved['backup'])->toMatch('#app/ai-backups/\d{8}-\d{6}-update_settings-[a-z0-9]{6}$#')
        ->and(File::get(base_path($saved['backup'].'/settings/snippets/head.html')))->toBe('<script>old()</script>');
    $manifest = json_decode(File::get(base_path($saved['backup'].'/manifest.json')), true);
    expect($manifest)->toMatchArray([
        'user' => ['id' => $this->user->id, 'email' => 'rina@example.com'],
        'token' => ['id' => AiToken::query()->sole()->id, 'name' => 'Claude'],
        'tool' => 'update_settings',
        'files' => [['path' => 'settings/snippets/head.html', 'action' => 'changed', 'sha256' => hash('sha256', '<script>old()</script>'), 'size' => 22]],
    ])->and($manifest['time'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/');

    // Invalid: nothing saved, nothing backed up.
    expect(agentTool($this->token, 'update_settings', ['section' => 'snippets', 'values' => ['head' => str_repeat('x', 300)]]))->toContain('Not saved')
        ->and(agentTool($this->token, 'code_backups', ['action' => 'list'])['backups'])->toHaveCount(1);

    $id = basename($saved['backup']);
    expect(agentTool($this->token, 'code_backups', ['action' => 'show', 'id' => $id])['files'][0]['content'])->toBe('<script>old()</script>');
    $restored = agentTool($this->token, 'code_backups', ['action' => 'restore', 'id' => $id]);
    expect($restored)->toMatchArray(['restored' => ['settings/snippets/head.html'], 'removed' => []])
        ->and((new SnippetSettings)->head)->toBe('<script>old()</script>')
        ->and(File::get(base_path($restored['backup'].'/settings/snippets/head.html')))->toBe('<script>new()</script>')
        ->and(agentTool($this->token, 'code_backups', ['action' => 'list'])['backups'][0])->toMatchArray(['tool' => 'code_backups', 'restores' => $id, 'user' => 'rina@example.com', 'token' => 'Claude']);

    // Restoring needs the section's permission; without it the backups aren't even listed.
    $this->user->revokePermissionTo('desk.settings.snippets');
    expect(agentTool($this->token, 'code_backups', ['action' => 'list'])['backups'])->toBe([])
        ->and(agentTool($this->token, 'code_backups', ['action' => 'restore', 'id' => $id]))->toContain('No such backup')
        ->and(agentTool($this->token, 'code_backups', ['action' => 'show', 'id' => '../../etc']))->toContain('No such backup');
});

it('changes no code when the backup can\'t be written', function () {
    $this->user->givePermissionTo('desk.settings.snippets');
    File::ensureDirectoryExists(storage_path('app'));
    File::put(storage_path('app/ai-backups'), 'not a folder');

    expect(agentTool($this->token, 'update_settings', ['section' => 'snippets', 'values' => ['head' => '<p>new</p>']]))->toContain('Nothing was changed')
        ->and((new SnippetSettings)->head)->toBe('');
    expect(fn () => app(CodeBackups::class)->backup('Bad Tool', [['path' => 'a.txt', 'action' => 'changed', 'before' => 'x']]))->toThrow(CodeBackupFailed::class);
});

it('names backup folders by the convention, one per change, even in the same second', function () {
    $this->freezeTime();
    $backups = app(CodeBackups::class);
    $one = $backups->backup('my_tool', [['path' => 'resources/css/site.css', 'action' => 'changed', 'before' => 'a{}']]);
    $two = $backups->backup('my_tool', [['path' => 'resources/css/site.css', 'action' => 'created', 'before' => null]]);

    expect($one)->not->toBe($two)
        ->and(basename($one))->toMatch('/^'.now()->utc()->format('Ymd-His').'-my_tool-[a-z0-9]{6}$/')
        ->and(File::get(base_path($one.'/resources/css/site.css')))->toBe('a{}')
        ->and(File::exists(base_path($two.'/resources/css/site.css')))->toBeFalse()
        ->and(fn () => $backups->backup('my_tool', [['path' => '../escape.css', 'action' => 'changed', 'before' => 'x']]))->toThrow(CodeBackupFailed::class);
});
