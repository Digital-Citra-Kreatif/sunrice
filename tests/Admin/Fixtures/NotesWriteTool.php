<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Ai\Tool;

#[Description('Rename a note.')]
final class NotesWriteTool extends Tool
{
    protected string $name = 'notes_rename';

    public function handle(Request $request): Response
    {
        app(ActivityLog::class)->record('updated', 'notes', 1, 'Groceries', ['changed' => ['title']]);

        return $this->json(['done' => true]);
    }
}
