<?php

namespace App\Console\Commands;

use App\Services\SiteIdentity\BotSignOn;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Spec 392: turns the bot's site menu and one-time sign-on on or off: the app_settings row `bot_sign_on.enabled` = 1, or
 * no row. It works only while the identity API is on (site-identity:switch). One database: run it on each server.
 */
class BotSignOnSwitch extends Command
{
    protected $signature = 'site-identity:bot-sign-on {state : on or off}';

    protected $description = 'Turn the incepxionbot site menu and sign-on on or off';

    public function handle(): int
    {
        $state = strtolower(trim((string) $this->argument('state')));
        if (!in_array($state, ['on', 'off'], true)) {
            $this->error('Write on or off.');

            return self::INVALID;
        }
        $on = $state === 'on';
        DB::transaction(function () use ($on) {
            DB::table('app_settings')->where('key', BotSignOn::KEY)->delete();
            if ($on) DB::table('app_settings')->insert(['key' => BotSignOn::KEY, 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
        });
        $this->info('Bot sign-on is ' . ($on ? 'on' : 'off') . ($on && !BotSignOn::enabled() ? ', but the site identity API is off, so it answers nothing yet.' : '.'));

        return self::SUCCESS;
    }
}
