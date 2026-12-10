<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Ai\AiUpload;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaConfig;
use Sunrice\Admin\Media\MediaFolder;

/**
 * The page an AI agent's upload link opens (request_upload): only the
 * user the agent works as, signed in, with "sunrice.media.upload", until
 * the link expires. Uploads show in the activity log as the agent's.
 *
 * @internal
 */
final class AiUploadController
{
    public function show(Request $request, string $batch): Response
    {
        $upload = $this->upload($request, $batch);
        $folder = $upload->folder_id !== null ? MediaFolder::query()->find($upload->folder_id) : null;

        return Inertia::render('Ai/Upload', [
            'batch' => $upload->batch,
            'agent' => $upload->token_name,
            'expired' => $upload->expired(),
            'expiresAt' => $upload->expires_at->toIso8601String(),
            'folder' => $folder === null ? null : ['id' => $folder->id, 'name' => $folder->name],
            'files' => $upload->files()->map(fn (Media $media) => MediaController::describe($media))->all(),
            'upload' => [
                'maxKb' => MediaConfig::maxKilobytes(),
                'accept' => implode(',', array_map(fn (string $ext) => ".{$ext}", MediaConfig::allowedExtensions())),
            ],
        ]);
    }

    public function store(Request $request, string $batch, UploadMedia $action, ActivityLog $activity): RedirectResponse
    {
        $upload = $this->upload($request, $batch);
        $request->validate(['file' => ['required', 'file']]);
        if ($upload->expired()) {
            throw ValidationException::withMessages(['file' => __('This upload link has expired. Ask the AI agent for a new one.')]);
        }
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $user = $request->user();
        $userId = $user?->getAuthIdentifier();

        $activity->withSource('ai', $upload->token_name, function () use ($action, $file, $upload, $userId): void {
            $media = $action->handle($file, [
                'folder_id' => $upload->folder(),
                'uploaded_by' => is_scalar($userId) ? (string) $userId : null,
            ]);
            $upload->add($media);
        });

        return back();
    }

    /** The link, if it's this user's; 404 for an unknown one, 403 for someone else's. */
    private function upload(Request $request, string $batch): AiUpload
    {
        $user = $request->user();
        abort_unless($user instanceof Authorizable && $user->can('sunrice.media.upload'), 403);
        $upload = AiUpload::find($batch);
        abort_if($upload === null, 404);
        $id = $user->getAuthIdentifier();
        abort_unless(is_scalar($id) && (string) $id === $upload->user_id, 403, __('This upload link is for another user: sign in as the user the AI agent works for.'));

        return $upload;
    }
}
