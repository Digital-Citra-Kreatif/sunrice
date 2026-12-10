<?php

declare(strict_types=1);

namespace Sunrice\Admin\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Sunrice\Admin\Ai\AiUpload;
use Sunrice\Admin\Ai\PanelServer;
use Sunrice\Admin\Ai\TokenScope;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\MediaConfig;
use Sunrice\Admin\Media\MediaFolder;
use Sunrice\Admin\Panel;

#[Description('Get files from the user: their attachments in the chat can\'t reach this panel, so ask for an upload link. Without "batch": makes a link (valid '.AiUpload::MINUTES.' minutes, only for the user you work as, signed in to the panel) where they drop any number of files of any type the media library accepts (images, video, audio, PDF, Word, Excel, CSV…). Send them the link, wait until they say they are done, then call again with "batch" to get the uploaded files (ids, names, types, sizes). Read a file\'s content with read_media.')]
final class RequestUpload extends Tool
{
    protected string $name = 'request_upload';

    public function handle(Request $request): Response
    {
        if (! $this->can('sunrice.media.upload')) {
            return $this->denied('upload media');
        }
        $user = auth(app(Panel::class)->getGuard())->id();
        $userId = is_scalar($user) ? (string) $user : '';

        $batch = $request->get('batch');
        if (is_string($batch) && $batch !== '') {
            $upload = AiUpload::find($batch);
            if ($upload === null || $upload->user_id !== $userId) {
                return Response::error('No upload link with this batch for your user. Make a new one with request_upload (no "batch").');
            }
            $files = $upload->files();

            return $this->json([
                'batch' => $upload->batch,
                'link_open' => ! $upload->expired(),
                'expires_at' => $upload->expires_at->toIso8601String(),
                'folder_id' => $upload->folder_id,
                'count' => $files->count(),
                'files' => $files->map(fn (Media $media) => ManageMedia::describe($media))->all(),
                'next' => $files->isEmpty()
                    ? ($upload->expired() ? 'Nothing was uploaded and the link has expired: make a new one if the user still wants to send files.' : 'Nothing uploaded yet. Wait for the user, then ask again.')
                    : 'Read a file with read_media (its id); use ids in media fields.',
            ]);
        }

        $args = $request->validate(['folder_id' => ['nullable', 'integer', Rule::exists(MediaFolder::class, 'id')]]);
        $token = app(TokenScope::class)->token;
        $upload = AiUpload::open($userId, $token !== null ? $token->name : PanelServer::LOCAL, isset($args['folder_id']) && is_int($args['folder_id']) ? $args['folder_id'] : null);

        return $this->json([
            'link' => route('sunrice.admin.ai.upload.show', ['batch' => $upload->batch]),
            'batch' => $upload->batch,
            'expires_at' => $upload->expires_at->toIso8601String(),
            'folder' => $upload->folder_id ?? 'A new folder "AI uploads {date time}" is made with the first file.',
            'max_file_size_kb' => MediaConfig::maxKilobytes(),
            'allowed_extensions' => MediaConfig::allowedExtensions(),
            'next' => 'Send the user this link. They must be signed in to the panel as you (the token\'s user). When they say they are done, call request_upload with {"batch": "'.$upload->batch.'"} to get the files.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'batch' => $schema->string()->description('A link\'s batch: lists the files uploaded through it. Leave out to make a new link.'),
            'folder_id' => $schema->integer()->description('New link: put the files into this folder instead of a new one.'),
        ];
    }
}
