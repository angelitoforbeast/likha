<?php

namespace App\Console\Commands;

use App\Services\SiteIdentity\IdentitySwitch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 379: turns the identity API, the /org-chart page and its nav link on or off together. On: the app_settings row
 * `site_identity.enabled` = 1 and the Org Chart link active. Off: the row removed and the link inactive, so the site is
 * as before 379 (Admin offered nowhere, /org-chart 404). One database: run it on each server.
 */
class SiteIdentitySwitch extends Command
{
    protected $signature = 'site-identity:switch {state : on or off}';

    protected $description = 'Turn the site identity API, the org chart page and its nav link on or off';

    public function handle(): int
    {
        $state = strtolower(trim((string) $this->argument('state')));
        if (!in_array($state, ['on', 'off'], true)) {
            $this->error('Write on or off.');

            return self::INVALID;
        }
        $on = $state === 'on';
        DB::transaction(function () use ($on) {
            DB::table('app_settings')->where('key', IdentitySwitch::KEY)->delete();
            if ($on) DB::table('app_settings')->insert(['key' => IdentitySwitch::KEY, 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
            if (Schema::hasTable('nav_links')) {
                DB::table('nav_links')->where('key', IdentitySwitch::CHART_LINK)->update(['is_active' => $on, 'updated_at' => now()]);
            }
        });
        $this->info('Site identity is ' . ($on ? 'on' : 'off') . '.');

        return self::SUCCESS;
    }
}
