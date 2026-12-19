<?php

namespace App\Http\Middleware;

use App\Support\PlatformHost;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Amendments 441-1 and 441-2: the platform screens are 404 on any host but the platform's own (PlatformHost). */
class PlatformHostOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!PlatformHost::is($request)) abort(404);

        return $next($request);
    }
}
