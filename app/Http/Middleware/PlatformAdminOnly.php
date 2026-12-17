<?php

namespace App\Http\Middleware;

use App\Support\PlatformAdmins;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Spec 414: the platform screens are 404 for everyone but a platform admin, before any other check answers. */
class PlatformAdminOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!PlatformAdmins::is($request->user())) abort(404);

        return $next($request);
    }
}
