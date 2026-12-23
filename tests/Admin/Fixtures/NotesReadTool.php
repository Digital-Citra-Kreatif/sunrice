<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Panel;

/** A named panel's tool that says who asks, where, and whether they have a right of the staff's. */
#[IsReadOnly]
#[Description('Read your notes.')]
final class NotesReadTool extends Tool
{
    protected string $name = 'notes_read';

    public function handle(Request $request): Response
    {
        return $this->json(['panel' => app(Panel::class)->getId(), 'user' => auth()->user()?->getAttribute('name'), 'staff' => $this->can('sunrice.users.view') || $this->can(Panel::ACCESS)]);
    }
}
