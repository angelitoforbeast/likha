<?php

namespace App\Console\Commands;

use App\Services\MetaAds\AccountHealth;
use App\Services\MetaAds\Graph;
use App\Services\MetaAds\Sync;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

/**
 * Ang Ads Manager report mula sa Meta API → ads_manager_reports (day + ad_id). Gumagana lang kapag naka-on ang write
 * mode. --scheduled: tinatawag kada minuto ng scheduler; tumatakbo lang sa oras ng schedule (Manila), o, kapag may
 * interval (spec 323), isang interval pagkatapos ng simula ng huling sync.
 */
class MetaAdsSync extends Command
{
    use \App\Console\Concerns\RunsForCompany; // spec 368: --company

    protected $signature = 'meta-ads:sync {--from= : Y-m-d} {--to= : Y-m-d} {--scheduled : tumakbo lang sa oras ng schedule}';

    protected $description = 'Write the Meta Ads API report into ads_manager_reports (only when write mode is on)';

    public function handle(Sync $sync): int
    {
        if (!Sync::writeMode()) {
            if (!$this->option('scheduled')) $this->warn('Write mode is off: nothing written. Use meta-ads:compare.');
            return self::SUCCESS;
        }
        if (!Sync::accounts()) {
            if (!$this->option('scheduled')) $this->warn(Sync::NO_ACCOUNTS . ' (meta-ads:accounts --set=ID,ID): nothing written.');
            return self::SUCCESS;
        }
        // Spec 323: with an interval set, one interval after the last sync's start (manual or scheduled) replaces the
        // schedule times; a failed or rate-limited run waits the interval too, so Meta is not asked every minute.
        if ($this->option('scheduled') && !(Sync::interval() !== null
            ? Sync::intervalDue()
            : in_array(Carbon::now('Asia/Manila')->format('H:i'), Sync::schedule(), true))) {
            return self::SUCCESS;
        }
        // Spec 374: the schedule times skip a sync still running, as the interval does (the 15 min after a sync are for Sync now only).
        if ($this->option('scheduled') && Sync::running() !== null) return self::SUCCESS;

        // Spec 431: --from/--to as given; without them 7 days for the day's first full sync, then 3 days.
        [$from, $to] = Sync::syncRange($this->option('from') ?: null, $this->option('to') ?: null);
        $log = $sync->run(Sync::startLog($from, $to, null), $from, $to);
        $this->info("Meta API sync #{$log->id} " . Sync::rangeLabel($from, $to) . ": {$log->status}, inserted {$log->inserted}, updated {$log->updated}, skipped {$log->skipped}");
        if ($log->error_message) $this->warn($log->error_message);

        // Spec 284: the ad-account read (balance, spend cap, status) is refreshed after each scheduled sync, so the
        // warning on /ads_manager/report is as recent as the sync. A failed read must not fail the sync.
        if ($this->option('scheduled')) {
            try {
                $health = app(AccountHealth::class)->refresh()['data'];
                $this->info('Ad accounts read: ' . count($health['rows'] ?? []) . ', warnings ' . count(AccountHealth::warnings($health)));
            } catch (Throwable $e) {
                $this->warn('Ad accounts read failed: ' . Graph::clean($e->getMessage()));
            }
        }

        return self::SUCCESS;
    }
}
