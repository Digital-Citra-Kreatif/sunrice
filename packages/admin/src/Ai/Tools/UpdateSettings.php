<?php

declare(strict_types=1);

namespace Sunrice\Admin\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Sunrice\Admin\Actions\Settings\UpdateSettings as UpdateSettingsAction;
use Sunrice\Admin\Ai\CodeBackupFailed;
use Sunrice\Admin\Ai\CodeBackups;
use Sunrice\Admin\Resources\Forms\Code;

#[Description('Change settings in a section: "values" holds only the settings to change; the others keep their values. Validated like the Settings page. Code settings (HTML, CSS, JavaScript snippets) are backed up first, in storage/app/ai-backups: the answer names the folder; code_backups restores it.')]
final class UpdateSettings extends ResourceTool
{
    protected string $name = 'update_settings';

    public function handle(Request $request): Response
    {
        $section = GetSettings::section($request->get('section'));
        $user = $this->user();
        if ($section === null || $user === null || ! $section->allows($user)) {
            return Response::error('No such settings section, or you may not edit it.');
        }
        $values = self::values($request->get('values'));
        if ($values === null) {
            return Response::error('Send "values": an object of setting => value.');
        }
        $current = CodeBackups::settingsInput($section);
        $backup = null;
        // Code settings (scripts, snippets) are backed up before they change; no backup, no change.
        $backupCode = function (array $new, array $old) use ($section, &$backup): void {
            $files = [];
            foreach ($section->fields() as $field) {
                $before = $old[$field->name] ?? '';
                if ($field instanceof Code && array_key_exists($field->name, $new) && is_string($before) && (string) (is_scalar($new[$field->name]) ? $new[$field->name] : '') !== $before) {
                    $files[] = ['path' => CodeBackups::settingPath($section->key(), $field->name, $field->getLanguage()), 'action' => 'changed', 'before' => $before];
                }
            }
            if ($files !== []) {
                $backup = app(CodeBackups::class)->backup($this->name(), $files);
            }
        };
        try {
            $changed = app(UpdateSettingsAction::class)->handle($section, [...$current, ...$values], $backupCode);
        } catch (ValidationException $e) {
            return Response::error('Not saved: '.implode(' ', array_filter($e->validator->errors()->all(), 'is_string')));
        } catch (CodeBackupFailed $e) {
            return Response::error($e->getMessage());
        }

        return $this->json(['saved' => true, 'changed' => $changed, ...($backup === null ? [] : ['backup' => $backup, 'note' => 'The code it replaced is backed up in this folder: tell the user. code_backups restores it.'])]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['section' => $schema->string()->required(), 'values' => $schema->object()->required()];
    }
}
