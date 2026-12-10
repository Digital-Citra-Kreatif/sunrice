<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Ai\TokenScope;
use Sunrice\Admin\Ai\Tools\ManageMedia;
use Sunrice\Admin\Ai\Tools\UploadMedia as UploadTool;
use Sunrice\Admin\Media\MediaFolder;

/**
 * POST /mcp/upload: files sent straight from an agent with a shell
 * (multipart "files[]", the same Bearer token as /mcp, after
 * AuthenticateAiToken). Not for read-only tokens; each file passes the
 * panel's upload checks and gets its own result.
 *
 * @internal
 */
final class AiFileUploadController
{
    public function __invoke(Request $request, UploadMedia $upload, TokenScope $scope): JsonResponse
    {
        if ($scope->readOnly()) {
            return response()->json(['error' => 'This access token is read-only, so it can\'t upload.'], 403);
        }
        $user = $request->user();
        if ($user === null || ! $user->can('sunrice.media.upload')) {
            return response()->json(['error' => 'You don\'t have permission to upload media (the "Upload media" permission).'], 403);
        }
        $validator = Validator::make($request->all(), [
            'files' => ['required', 'array', 'list', 'min:1', 'max:'.UploadTool::MAX_FILES],
            'folder_id' => ['nullable', 'integer', Rule::exists(MediaFolder::class, 'id')],
        ], [
            'files.required' => 'Send the files as multipart form data in "files[]".',
            'files.max' => 'At most '.UploadTool::MAX_FILES.' files per request: send the rest in another one.',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => implode(' ', $validator->errors()->all())], 422);
        }
        $folder = $request->integer('folder_id') ?: null;
        $userId = $user->getAuthIdentifier();

        $results = [];
        foreach ((array) $request->file('files') as $i => $file) {
            if (! $file instanceof UploadedFile) {
                $results[] = ['index' => $i, 'uploaded' => false, 'filename' => null, 'error' => 'Not a file.'];

                continue;
            }
            try {
                $media = $upload->handle($file, ['folder_id' => $folder, 'uploaded_by' => is_scalar($userId) ? (string) $userId : null]);
                $results[] = ['index' => $i, 'uploaded' => true, ...ManageMedia::describe($media)];
            } catch (ValidationException $e) {
                $results[] = ['index' => $i, 'uploaded' => false, 'filename' => $file->getClientOriginalName(), 'error' => implode(' ', $e->validator->errors()->all())];
            }
        }
        $uploaded = count(array_filter($results, fn (array $r): bool => $r['uploaded'] === true));

        return response()->json(['uploaded' => $uploaded, 'refused' => count($results) - $uploaded, 'files' => $results], $uploaded > 0 ? 201 : 422);
    }
}
