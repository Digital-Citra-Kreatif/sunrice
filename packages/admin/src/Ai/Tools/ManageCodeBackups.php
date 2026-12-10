<?php

declare(strict_types=1);

namespace Sunrice\Admin\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Ai\CodeBackupFailed;
use Sunrice\Admin\Ai\CodeBackups;
use Sunrice\Admin\Ai\TokenScope;

#[Description('The backups taken before an AI agent changes code (templates, code settings), in storage/app/ai-backups. "list": newest first, with what each changed ("path" filters by file). "show" (id): one backup\'s manifest and the kept files. "restore" (id): puts its files back as they were before that change, backing up the current versions first (that new folder is in the answer: tell the user); templates are checked like cms_write_template. Restoring needs the same permission as the change; read-only tokens may only list and show. Ask the user before restoring.')]
final class ManageCodeBackups extends ResourceTool
{
    protected string $name = 'code_backups';

    /** Read-only tokens may list and show (restore is refused to them). */
    public function shouldRegister(): bool
    {
        return true;
    }

    public function handle(Request $request): Response
    {
        /** @var array{action: string, id?: string|null, path?: string|null, limit?: int|null} $args */
        $args = $request->validate([
            'action' => ['required', 'string', 'in:list,show,restore'],
            'id' => ['nullable', 'required_if:action,show,restore', 'string', 'max:120'],
            'path' => ['nullable', 'string', 'max:300'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $this->user();
        if ($user === null) {
            return $this->denied('see code backups');
        }
        $backups = app(CodeBackups::class);

        if ($args['action'] === 'list') {
            $path = $args['path'] ?? null;
            $list = array_values(array_filter($backups->visibleTo($user), fn (array $b): bool => $path === null
                || array_filter($b['files'], fn (array $f): bool => str_contains($f['path'], $path)) !== []));

            return $this->json(['directory' => CodeBackups::relative($backups->directory()), 'backups' => array_map(fn (array $b): array => [
                'id' => $b['id'],
                'time' => $b['time'] ?? null,
                'tool' => $b['tool'] ?? null,
                'user' => $b['user']['email'] ?? null,
                'token' => $b['token']['name'] ?? null,
                'files' => array_map(fn (array $f): string => "{$f['action']} {$f['path']}", $b['files']),
                ...($b['restores'] !== null ? ['restores' => $b['restores']] : []),
            ], array_slice($list, 0, $args['limit'] ?? 20))]);
        }

        $backup = $backups->find((string) ($args['id'] ?? ''));
        if ($backup === null || ! $backups->visible($user, $backup)) {
            return Response::error('No such backup. "list" shows them.');
        }

        if ($args['action'] === 'show') {
            return $this->json([...$backup, 'files' => array_map(fn (array $f): array => [
                ...$f,
                'content' => $f['action'] === 'created' ? null : mb_substr((string) $backups->stored($backup['id'], $f['path']), 0, 50000),
            ], $backup['files'])]);
        }

        if (app(TokenScope::class)->readOnly()) {
            return $this->denied('restore code backups');
        }
        try {
            $result = $backups->restore($backup['id'], $user);
        } catch (CodeBackupFailed $e) {
            return Response::error($e->getMessage());
        }
        app(ActivityLog::class)->record('restored', 'code backup', null, $backup['id'], ['files' => [...$result['restored'], ...$result['removed']]]);

        return $this->json([...$result, 'note' => "The versions this replaced are backed up in {$result['backup']}: tell the user."]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'show', 'restore'])->required(),
            'id' => $schema->string()->description('show, restore: the backup\'s id (its folder name).'),
            'path' => $schema->string()->description('list: only backups of files whose path contains this.'),
            'limit' => $schema->integer()->description('list: at most this many (20).'),
        ];
    }
}
