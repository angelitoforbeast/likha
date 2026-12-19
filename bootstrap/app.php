<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // ✅ Trust proxy headers (Heroku / reverse proxies)
        $middleware->trustProxies(at: '*');

        // ✅ Ensure alias exists (safe kahit meron na sa Kernel)
        $middleware->alias([
            'allowed_ip' => \App\Http\Middleware\AllowedIpMiddleware::class,
        ]);

        // Last seen at staff_events ng naka-login na staff (para sa staff feed ng owner).
        $middleware->appendToGroup('web', \App\Http\Middleware\RecordStaffActivity::class);

        // Spec 294: who each page would block, per role (record mode never blocks; enforce answers 403).
        $middleware->appendToGroup('web', \App\Http\Middleware\RecordPageAccess::class);

        // Spec 368-1: a signed-in user's request runs with the user's company's config values (only with APP_COMPANY_ROWS on).
        $middleware->appendToGroup('web', \App\Http\Middleware\ApplyCompanyConfig::class);

        // Amendments 441-1/441-2: the platform screens are 404 on any host but the platform's own, before sign-in too: the
        // host check runs before auth (which would otherwise send a guest to /login first).
        $middleware->prependToPriorityList(\Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class, \App\Http\Middleware\PlatformHostOnly::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Huwag kailanman i-flash sa session ang API key fields (/boardroom/agents) kapag may validation error.
        // access_token: the Botcake account token (spec 272); app_secret: the Meta app secret (spec 281)
        $exceptions->dontFlash(['api_key', 'access_token', 'app_secret']);
        // Spec 357: a body over post_max_size is refused by the framework before routing; on the three read paths it
        // still gets the read API's own answer (405 for a wrong method, else 413), so Forbeast sees only its codes.
        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, \Illuminate\Http\Request $request) {
            if (!preg_match('#^/api/gateway/site/reads/(replies|results|nav|cpp|page/[a-z0-9][a-z0-9_-]{0,63})$#D', $request->getPathInfo())) return null;

            return \App\Services\SiteRead\SiteReadResponse::error($request->getRealMethod() === 'GET' ? 'body' : 'method');
        });
    })->create();
