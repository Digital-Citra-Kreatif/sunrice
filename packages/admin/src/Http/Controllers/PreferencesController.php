<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Preferences\Preferences;
use Sunrice\Admin\Users\Impersonation;

/**
 * The signed-in user's own preferences as JSON (useTablePreferences):
 * anyone with panel access reads and writes their own, never another's.
 *
 * @internal
 */
final class PreferencesController
{
    public function __construct(private readonly Preferences $preferences) {}

    /** And whose they are: a page the browser kept is shown again only to the same person (private-history.ts). */
    public function show(Request $request, string $key, Panel $panel, Impersonation $impersonation): JsonResponse
    {
        $user = self::user($request);

        return response()->json([
            'key' => $key,
            'value' => $this->preferences->get($user, $key),
            'user' => $user->getAuthIdentifier(),
            'by' => $panel->isDefault() ? $impersonation->impersonator()['name'] ?? null : null,
        ]);
    }

    /** `{"value": …}`: kept as it is; null forgets it. */
    public function update(Request $request, string $key): JsonResponse
    {
        $request->validate(['value' => ['present']]);
        $value = $request->input('value');
        if (strlen((string) json_encode($value)) > Preferences::MAX_BYTES) {
            throw ValidationException::withMessages(['value' => __('That is too much to keep as a preference.')]);
        }
        try {
            $this->preferences->set(self::user($request), $key, $value);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['key' => $e->getMessage()]);
        }

        return response()->json(['key' => $key, 'value' => $value]);
    }

    private static function user(Request $request): Authenticatable
    {
        $user = $request->user();
        abort_unless($user instanceof Authenticatable, 403);

        return $user;
    }
}
