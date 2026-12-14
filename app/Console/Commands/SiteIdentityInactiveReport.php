<?php

namespace App\Console\Commands;

use App\Support\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 379 (ruling 3): run before turning the identity API on. Turning it on also makes /login refuse deactivated
 * people (employee_profiles.status Inactive), so this lists, per company, the deactivated people who signed in during
 * the last 30 days: they would be signed out of the site after the switch. Counts and user ids only: no names, no emails.
 * Read-only.
 */
class SiteIdentityInactiveReport extends Command
{
    protected $signature = 'site-identity:inactive-report {--days=30 : how far back a sign-in counts}';

    protected $description = 'Spec 379: per company, deactivated people who signed in recently (ids only), before turning site_identity.enabled on';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        if (!Schema::hasColumn('users', 'last_login_at')) {
            $this->error('users.last_login_at is missing on this database; nothing can be counted.');

            return self::FAILURE;
        }
        $since = now()->subDays($days);
        $ids = DB::table('users as u')
            ->join('employee_profiles as ep', 'ep.user_id', '=', 'u.id')
            ->whereRaw("LOWER(TRIM(ep.status)) = 'inactive'")
            ->where('u.last_login_at', '>=', $since)
            ->orderBy('u.id')->limit(10000)
            ->distinct()->pluck('u.id')->map(fn ($id) => (int) $id)->all();

        $by = [];
        foreach (Company::active() as $co) $by[$co] = [];
        foreach ($ids as $id) $by[Company::ofUser($id)][] = $id;

        $this->line("Deactivated people who signed in during the last {$days} days (since {$since->toDateTimeString()}):");
        foreach ($by as $co => $list) {
            $this->line(sprintf('%s: %d%s', $co, count($list), $list === [] ? '' : ' (user ids: ' . implode(', ', $list) . ')'));
        }

        return self::SUCCESS;
    }
}
