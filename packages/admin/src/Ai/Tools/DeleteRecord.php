<?php

declare(strict_types=1);

namespace Sunrice\Admin\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Resources\RegisteredResource;
use Sunrice\Admin\Resources\Tables\ActionFailed;

#[IsDestructive]
#[Description('Move a record to the trash, as its screen\'s delete button does, where it can be restored. Only for resources with a trash: AI agents never delete permanently, so other records are refused (a person deletes them in the admin). Ask the user first.')]
final class DeleteRecord extends ResourceTool
{
    protected string $name = 'delete_record';

    public function handle(Request $request): Response
    {
        $resource = $this->findResource($request);
        if ($resource instanceof Response) {
            return $resource;
        }

        return $resource->attempt(fn (): Response => $this->delete($request, $resource));
    }

    private function delete(Request $request, RegisteredResource $resource): Response
    {
        $user = $this->user();
        if ($user === null || ! $resource->allows($user, 'delete')) {
            return $this->denied('delete this record');
        }
        $record = $this->findRecord($resource, $request->get('id'));
        if ($record === null) {
            return Response::error('No such record.');
        }
        if (! $resource->allows($user, 'delete', $record)) {
            return $this->denied('delete this record');
        }
        if (! $resource->softDeletes()) {
            return $this->neverDelete(self::BY_A_PERSON);
        }
        $title = $resource->class::title($record);
        try {
            // A resource may delete its own way: what isn't in the trash afterwards is put back.
            $resource->write(fn () => DB::transaction(function () use ($resource, $record): void {
                $resource->class::deleteRecord($record);
                if (! self::trashed($resource, $record)) {
                    throw new ActionFailed(self::NEVER_DELETE.' '.self::BY_A_PERSON);
                }
            }));
        } catch (ActionFailed $failed) {
            return Response::error($failed->getMessage());
        }
        app(ActivityLog::class)->record('deleted', $resource->key(), $record, $title);

        return $this->json(['trashed' => true, 'title' => $title, 'note' => 'In the trash: it can be restored.']);
    }

    /** Whether the record is still there, in the trash. */
    private static function trashed(RegisteredResource $resource, Model $record): bool
    {
        $model = $resource->class::model();
        /** @var Builder<Model> $query */
        $query = $model::query()->withoutGlobalScope(SoftDeletingScope::class);
        $kept = $query->whereKey($record->getKey())->first();

        return $kept !== null && method_exists($kept, 'trashed') && $kept->trashed();
    }

    public function schema(JsonSchema $schema): array
    {
        return ['resource' => $schema->string()->required(), 'id' => $schema->string()->required()];
    }
}
