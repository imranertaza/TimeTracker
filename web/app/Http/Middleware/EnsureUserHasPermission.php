<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user || ! $user->is_active) {
            abort(403, 'Your account is not active.');
        }

        if ($permissions !== [] && ! $user->hasAnyPermission($permissions)) {
            abort(403, 'You do not have permission to access this page.');
        }

        return $next($request);
    }
}
