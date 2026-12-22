<?php

namespace App\Http\Middleware;

use App\Support\NavAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Amendment 462-1: a screen that had no role check opens only for the Owner and CEOs (NavAccess: always) and for a role
 * that has one of the given nav links visible in /owner/nav-settings. Everyone else: 403 on the page and on every write,
 * before the controller runs, so nothing is saved. Use: NavAccessOnly::class . ':/jnt/accounts,/jnt/accounts/mapping'.
 */
class NavAccessOnly
{
    public function handle(Request $request, Closure $next, string ...$urls): Response
    {
        $user = $request->user();
        if ($user === null || !NavAccess::allows($user->employeeProfile?->role, $urls)) abort(403);

        return $next($request);
    }
}
