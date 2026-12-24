<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Users\Impersonation;

/**
 * Whose panel it is now, for a page the browser kept from before
 * (private-history.ts). Someone who isn't signed in gets a 401.
 *
 * @internal
 */
final class SignedInController
{
    public function __invoke(Request $request, Panel $panel, Impersonation $impersonation): JsonResponse
    {
        return response()->json([
            'user' => $request->user()?->getAuthIdentifier(),
            'by' => $panel->isDefault() ? $impersonation->impersonator()['name'] ?? null : null,
        ])->header('Cache-Control', 'no-store, private');
    }
}
