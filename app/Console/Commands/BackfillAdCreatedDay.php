<?php

namespace App\Console\Commands;

use App\Services\MetaAds\Connections;
use App\Services\MetaAds\CreatedDay;
use App\Services\MetaAds\Graph;
use App\Services\MetaAds\GraphException;
use App\Services\MetaAds\Sync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * Spec 352 S-352.4: fills ad_catalog.ad_created_day of the rows that lack it, from Meta's created_time, by ad id: 50 per
 * call to `act_<account>/ads` (filter ad.id IN), through the sync's connections and token rule (the selected ad accounts,
 * each through the first connection that has it and is not expired). A batch asks the accounts one by one until every
 * ad is found; an ad no account has (deleted, or of an account not connected) stays without a day and the page uses its
 * first_started.
 *
 * Dry run by default: Meta is asked and the counts are printed (rows to fill, found, not found), nothing is written.
 * --write writes. Bounded by --limit rows per run, in row id order from --after, with --pause ms between calls. A rate
 * limit, an expired token or a Meta error stops the run after the last finished batch and prints the --after to resume.
 * Run on production only as a release step, with the owner's yes.
 */
class BackfillAdCreatedDay extends Command
{
    use \App\Console\Concerns\RunsForCompany; // spec 368b: --company (the company's connections and pages)

    protected $signature = 'ads:backfill-created-day
        {--write : Write the days (default: dry run, counts only)}
        {--after=0 : Start after this ad_catalog row id}
        {--limit=5000 : At most this many rows this run}
        {--pause=1000 : Milliseconds between Meta calls}';

    protected $description = 'Fill ad_catalog.ad_created_day from Meta created_time, 50 ads per call (dry run unless --write)';

    public const BATCH = 50;

    public function handle(Connections $connections, Graph $graph): int
    {
        if (! CreatedDay::enabled()) {
            $this->error('ad_catalog.ad_created_day is missing: run the migration first.');

            return self::FAILURE;
        }
        $write = (bool) $this->option('write');
        $after = max(0, (int) $this->option('after'));
        $limit = max(1, (int) $this->option('limit'));
        $pause = max(0, (int) $this->option('pause'));

        $tokens = $this->tokens($connections);
        // Spec 368b: the catalog rows of the company's pages only (no clause with one company on the server).
        $rows = \App\Support\Company::scope(DB::table('ad_catalog'), 'page_name')->whereNull(CreatedDay::COLUMN)->where('id', '>', $after)
            ->orderBy('id')->limit($limit)->get(['id', 'ad_id', 'account_id']);
        $this->line('Rows to fill: '.$rows->count());
        if (! $tokens) {
            $this->error('No connected ad account with a usable token: nothing asked.');

            return self::FAILURE;
        }

        $found = $notFound = $written = $calls = 0;
        $last = $after;
        foreach ($rows->chunk(self::BATCH) as $batch) {
            $want = [];
            foreach ($batch as $r) {
                $id = trim((string) $r->ad_id);
                if (preg_match('/^\d{1,64}$/D', $id) === 1) {
                    $want[$id] = trim((string) $r->account_id);
                }
            }
            $days = [];
            try {
                foreach ($this->accountOrder($tokens, array_values($want)) as $acc) {
                    if (! $want) {
                        break;
                    }
                    if ($calls++ > 0 && $pause > 0) {
                        Sleep::for($pause)->milliseconds();
                    }
                    try {
                        $answer = $graph->all('act_'.$acc.'/ads', [
                            'fields' => 'id,created_time',
                            'filtering' => json_encode([['field' => 'ad.id', 'operator' => 'IN', 'value' => array_map('strval', array_keys($want))]]),
                            'limit' => 100,
                        ], $tokens[$acc]);
                    } catch (GraphException $e) {
                        // Only a rate limit or an expired token stops the run; any other error (no permission on that
                        // account, …) leaves that account out for the rest of the run.
                        if ($e->rateLimited() || $e->tokenExpired()) {
                            throw $e;
                        }
                        $this->warn('Skipped act_'.$acc.' for the rest of this run: '.Graph::clean($e->getMessage()));
                        unset($tokens[$acc]);

                        continue;
                    }
                    foreach ($answer as $ad) {
                        $id = is_array($ad) && is_scalar($ad['id'] ?? null) ? trim((string) $ad['id']) : '';
                        $day = CreatedDay::day($ad['created_time'] ?? null);
                        if (isset($want[$id]) && $day !== null) {
                            $days[$day][] = $id;
                            unset($want[$id]);
                        }
                    }
                }
            } catch (GraphException $e) {
                $this->error('Stopped: '.Graph::clean($e->getMessage()));
                $this->summary($found, $notFound, $written, $calls, $write, $last);

                return self::FAILURE;
            }

            foreach ($days as $day => $ids) {
                $found += count($ids);
                if ($write) {
                    $written += DB::table('ad_catalog')->whereIn('ad_id', $ids)->whereNull(CreatedDay::COLUMN)
                        ->update([CreatedDay::COLUMN => $day, 'updated_at' => now()]);
                }
            }
            $notFound += $batch->count() - array_sum(array_map('count', $days));
            $last = (int) $batch->last()->id;
        }

        $this->summary($found, $notFound, $written, $calls, $write, $last);

        return self::SUCCESS;
    }

    private function summary(int $found, int $notFound, int $written, int $calls, bool $write, int $last): void
    {
        $this->line('Found: '.$found);
        $this->line('Not found: '.$notFound);
        $this->line('Meta calls: '.$calls);
        $this->line($write ? 'Written: '.$written : 'Dry run: nothing written (add --write to write).');
        $this->line('Last row id done: '.$last.' (resume with --after='.$last.')');
    }

    /**
     * The sync's rule: the selected ad accounts, each with the token of the first connection that has it and is not
     * expired. @return array<string, string> account id => token
     */
    private function tokens(Connections $connections): array
    {
        $all = $connections->all();
        $selected = array_flip(Sync::accounts(Sync::current($all)));
        $out = [];
        foreach ($all as $c) {
            $token = $connections->token($c);
            if (($c['status'] ?? 'ok') === 'expired' || $token === null) {
                continue;
            }
            foreach ($c['ad_accounts'] ?? [] as $acc) {
                $id = trim((string) ($acc['id'] ?? ''));
                if ($id !== '' && isset($selected[$id]) && ! isset($out[$id])) {
                    $out[$id] = $token;
                }
            }
        }

        return $out;
    }

    /** The batch's own accounts (ad_catalog.account_id, "act_" or not) first, then the other selected accounts. */
    private function accountOrder(array $tokens, array $rowAccounts): array
    {
        $first = [];
        foreach ($rowAccounts as $a) {
            $a = preg_replace('/^act_/', '', $a);
            if ($a !== '' && isset($tokens[$a])) {
                $first[$a] = true;
            }
        }

        return array_values(array_unique(array_merge(array_map('strval', array_keys($first)), array_map('strval', array_keys($tokens)))));
    }
}
