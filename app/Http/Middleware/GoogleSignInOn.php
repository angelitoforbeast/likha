<?php

namespace App\Http\Middleware;

use App\Services\GoogleSignIn\GoogleSignIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Spec 391: every /auth/google/* route is 404 until both Google sign-in keys are set, before any other check. */
class GoogleSignInOn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!GoogleSignIn::configured()) abort(404);

        return $next($request);
    }
}
