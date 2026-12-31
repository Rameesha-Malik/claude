<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate a route group to a specific user_type ('admin' or 'student').
 * Separate from Spatie's role/permission checks: this is the coarse
 * "which portal" split, permissions handle "which admin screens".
 */
class EnsureUserType
{
    public function handle(Request $request, Closure $next, string $type): Response
    {
        // Client: an admin should be able to open any student-portal page
        // (course detail, checkout, etc.) to review what students see,
        // without needing a separate student account. One-way only -- this
        // only widens access when the route itself requires 'student';
        // a student's own user_type is never 'admin', so this doesn't
        // loosen an admin-only route the other direction.
        $userType = $request->user()?->user_type;
        abort_unless($userType === $type || $userType === 'admin', 403);

        return $next($request);
    }
}
