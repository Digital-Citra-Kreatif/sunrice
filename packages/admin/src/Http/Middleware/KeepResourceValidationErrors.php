<?php

declare(strict_types=1);

namespace Sunrice\Admin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** @internal The Inertia resource form keeps its own unsaved values. */
final class KeepResourceValidationErrors
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->headers->has('X-Inertia') && $response->isRedirection() && $request->session()->has('errors')) {
            // A large value flashed alongside the errors can overflow a cookie session.
            $request->session()->forget('_old_input');
        }

        return $response;
    }
}
