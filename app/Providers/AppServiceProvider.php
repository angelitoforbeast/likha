<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Auth;
use App\Models\Task;
use Google_Client;
use Google_Service_Sheets;
use Google_Service_Sheets_ClearValuesRequest;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Iisang PageSettings kada request o job: ang memo ng mga setting ng page ay hindi lumalampas sa isang takbo.
        $this->app->scoped(\App\Services\PageSettings::class);
        // Tahasang rehistro ng re-check ng remembered login, para hindi ito
        // umasa sa event discovery o sa naka-cache na events file. Dito sa register() (hindi sa boot()) para
        // mauna ito sa mga listener na galing sa discovery, na ikinakabit lang kapag nagbu-boot na ang app.
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Auth\Events\Login::class,
            [\App\Listeners\RefuseRememberedLoginUnlessCeo::class, 'recheckRememberedLogin']
        );
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Auth\Events\Logout::class,
            [\App\Listeners\RefuseRememberedLoginUnlessCeo::class, 'forgetSinceCookie']
        );
        // last_login_at at login/logout sa staff_events.
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Auth\Events\Login::class,
            [\App\Listeners\StaffLoginActivity::class, 'recordLogin']
        );
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Auth\Events\Logout::class,
            [\App\Listeners\StaffLoginActivity::class, 'recordLogout']
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Spec 368: a queued job runs as the company that dispatched it (the user's, or the one set with Company::as).
        // Spec 368-1: the server's own company's rows over today's env values (only with APP_COMPANY_ROWS on).
        if (config('company.rows')) \App\Support\CompanyConfig::apply(null);
        \Illuminate\Support\Facades\Queue::createPayloadUsing(fn () => ['company' => \App\Support\Company::current()]);
        // Spec 368c: a job that meets an inactive company is dropped once with a log line, not retried or failed.
        \Illuminate\Support\Facades\Bus::pipeThrough([\App\Support\CompanyJobGuard::class]);
        // Spec 368d item 4: enterJob refuses a company that is no longer active; the refusal is kept and the job guard
        // drops the job inside the Bus pipe (a throw here, outside the pipe, would retry the job and fail it).
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class, function ($e) {
            try {
                \App\Support\Company::enterJob((string) ($e->job->uuid() ?? $e->job->getJobId()), $e->job->payload()['company'] ?? null);
            } catch (\App\Support\CompanyInactive) {
            }
        });
        foreach ([\Illuminate\Queue\Events\JobProcessed::class, \Illuminate\Queue\Events\JobFailed::class, \Illuminate\Queue\Events\JobExceptionOccurred::class] as $done) {
            \Illuminate\Support\Facades\Event::listen($done, fn ($e) => \App\Support\Company::leaveJob((string) ($e->job->uuid() ?? $e->job->getJobId())));
        }

        // /api/botcake/chat: kada IP, ayon sa services.botcake.chat_rate (binabasa kada request). Ang IP ng Botcake at ang
        // test IP ay walang limit (Limit::none: walang cache write, na nag-deadlock sa dami ng chat).
        \Illuminate\Support\Facades\RateLimiter::for('botcake-chat', fn (\Illuminate\Http\Request $request) =>
            \App\Services\BotcakeChatGuard::unlimited((string) $request->server('REMOTE_ADDR'))
                ? \Illuminate\Cache\RateLimiting\Limit::none()
                : \Illuminate\Cache\RateLimiting\Limit::perMinute(max(1, (int) config('services.botcake.chat_rate')))->by($request->ip()));

        // Force HTTPS in production
        if (env('APP_ENV') === 'production') {
            URL::forceScheme('https');
        }

        // Make per-user pending task count available in all views.
        // Memoized per request (keyed by user id) — a composer('*') otherwise
        // re-runs these 2 count queries for EVERY rendered sub-view/component
        // (dozens of duplicate queries per page load).
        View::composer('*', function ($view) {
            static $cache = [];
            $user = Auth::user();
            $uid  = $user?->id ?? 0;

            if (! array_key_exists($uid, $cache)) {
                $cache[$uid] = $user ? [
                    Task::where('status', 'pending')->where('user_id', $uid)->count(),
                    Task::where('status', 'in_progress')->where('user_id', $uid)->count(),
                ] : [0, 0];
            }

            $view->with('pendingTaskCount', $cache[$uid][0])
                 ->with('inProgressTaskCount', $cache[$uid][1]);
        });

    }
}
