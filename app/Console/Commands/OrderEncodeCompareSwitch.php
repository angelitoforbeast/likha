<?php

namespace App\Console\Commands;

use App\Services\OrderEncode\CompareSwitch;
use Illuminate\Console\Command;

/**
 * Spec 399: turns order-encode:compare and order-encode:compare-final on or off together (app_settings
 * `order_encode.compare_enabled`), or shows the state. One database: run it on each server.
 */
class OrderEncodeCompareSwitch extends Command
{
    protected $signature = 'order-encode:compare-switch {state : on, off or status}';

    protected $description = 'Turn the order-encode compare jobs (compare, compare-final) on or off, or show the state';

    public function handle(): int
    {
        $state = strtolower(trim((string) $this->argument('state')));
        if (!in_array($state, ['on', 'off', 'status'], true)) {
            $this->error('Write on, off or status.');

            return self::INVALID;
        }
        if ($state !== 'status') CompareSwitch::set($state === 'on');
        $this->info('Order encode compare is ' . (CompareSwitch::enabled() ? 'on' : 'off') . '.');

        return self::SUCCESS;
    }
}
