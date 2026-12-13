<?php

namespace App\Console\Commands;

use App\Models\PageSetting;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\PageTransfers;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Throwable;

/**
 * Spec 378: after a company moves to another address, points the events webhook of each of its gateway pages at the
 * company's events URL (Gateways::eventsUrl: the address of the page's company). A gateway page is a page of the company
 * with its own token on a set-up gateway (forbeast, incepxionbot); each gateway of the page is done apart.
 *
 * Per page and gateway: GET the page with its own token (ForbeastPageSetup::probe). Its webhook already the target:
 * "already", nothing written. Else ForbeastPageSetup::connect, as the page's Save/Test does (a new webhook secret, stored
 * only after the gateway's 2xx, and token_status), then the page is read back from the gateway (GET /v1/pages/{id}, as
 * retest does): "ok" when its webhook is now the target, else "mismatch". --dry-run only reads: each page with its current
 * and target host. --page (repeatable, a page name or its page id) limits the run to those pages, e.g. one at a time.
 *
 * Review fixes: a webhook at a host that is not this app's (Company::siteHosts) is "skipped", never taken over (a null
 * webhook is repointed), and a page with a transfer hold row is "skipped" without a call. A 429 from the gateway stops the
 * run and prints the --page list to resume with.
 *
 * Runs as --company (RunsForCompany). A short sleep between pages (--sleep-ms, at least 200) keeps it under the gateway's rate. A
 * failed page is reported and the others go on; the exit code is a failure when any page failed, did not read back as
 * the target (mismatch) or was named with --page but is no gateway page of the company. Safe to run again: pages already
 * pointed are skipped.
 */
class ForbeastRepointWebhooks extends Command
{
    use \App\Console\Concerns\RunsForCompany;
    use \App\Console\Concerns\RepointRun;

    protected $signature = 'forbeast:repoint-webhooks
        {--page=* : Only this page (its name or page id); repeat for more. Default: every gateway page of the company}
        {--dry-run : List each page with its current and target host; write nothing}
        {--sleep-ms=500 : Wait between pages, in milliseconds (at least 200)}';

    protected $description = 'Point the gateway events webhook of each of the company\'s gateway pages at the company\'s events URL (spec 378)';

    public function handle(PageSettings $settings, ForbeastPageSetup $setup): int
    {
        $co = Company::current();
        $dry = (bool) $this->option('dry-run');
        $sleep = $this->sleepMs();
        $count = ['ok' => 0, 'mismatch' => 0, 'already' => 0, 'skipped' => 0, 'failed' => 0, 'would' => 0];
        $pages = $this->pages($settings, $co);
        $named = array_values(array_filter(array_map(fn ($p) => trim((string) $p), (array) $this->option('page')), fn ($p) => $p !== ''));
        if ($named !== []) {
            $picked = [];
            foreach ($named as $n) {
                $hit = array_filter($pages, fn ($p) => $settings->pageKey($p[0]) === $settings->pageKey($n) || $p[2] === $n);
                if ($hit === []) {
                    $count['failed']++;
                    $this->line("{$n}: failed (not a gateway page of {$co})");
                }
                foreach ($hit as $k => $p) $picked[$k] = $p;
            }
            ksort($picked);
            $pages = array_values($picked);
        }
        $pages = array_values($pages);
        $hosts = Company::siteHosts();
        // Review minor: a 429 from the gateway (on any call of a page) stops the run; the listener is on for this run only.
        $limited = false;
        $listening = true;
        Event::listen(ResponseReceived::class, function (ResponseReceived $e) use (&$limited, &$listening) {
            if ($listening && $e->response->status() === 429) $limited = true;
        });
        $stop = null;

        try {
            foreach ($pages as $i => [$page, $gateway, $pageId]) {
                if ($i > 0) usleep($sleep * 1000);
                $label = $page . ' [' . $gateway . ']';
                // Review fix 2: a page in a transfer (its hold row) is not touched, not even read.
                if (trim((string) $settings->get($page, PageTransfers::HOLD_PROVIDER, PageTransfers::HOLD_KEY)) !== '') {
                    $count['skipped']++;
                    $this->line("{$label}: skipped (transfer hold)");
                    continue;
                }
                try {
                    $this->one($setup->on($gateway), $page, $gateway, $pageId, $label, $hosts, $dry, $count);
                } catch (Throwable $e) {
                    report($e);
                    $count['failed']++;
                    $this->line("{$label}: failed (" . class_basename($e) . ')');
                }
                if ($limited) {
                    $stop = $this->stopLine('the gateway answered 429 (too many requests)', $page, array_map(fn ($p) => $p[0], array_slice($pages, $i)));
                    break;
                }
            }
        } finally {
            $listening = false;
        }

        if ($stop !== null) $this->error($stop);
        $this->info($co . ': ' . ($dry ? $count['would'] . ' to repoint, ' : $count['ok'] . ' ok, ' . $count['mismatch'] . ' mismatch, ')
            . $count['already'] . ' already, ' . $count['skipped'] . ' skipped, ' . $count['failed'] . ' failed.');

        return $stop !== null || $count['failed'] + $count['mismatch'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** One page and gateway: prints its line and counts it. */
    private function one(ForbeastPageSetup $gw, string $page, string $gateway, string $pageId, string $label, array $hosts, bool $dry, array &$count): void
    {
        $target = Gateways::eventsUrl($gateway, $page);
        $p = $gw->probe($pageId, $gw->token($page), $page);
        if ($p['status'] !== 'ok') {
            $count['failed']++;
            $this->line("{$label}: failed (" . ($p['error'] ?? $p['status']) . ')');
            return;
        }
        $current = $p['webhook'] === null ? null : rtrim((string) $p['webhook'], '/');
        $arrow = (self::host($current) ?? 'none') . ' -> ' . self::host($target);
        if ($current === $target) {
            $count['already']++;
            $this->line("{$label}: {$arrow}: already");
            return;
        }
        // Review fix 2: only a webhook of this app (or none) is repointed; another site's webhook is left as it is.
        if ($current !== null && !in_array(self::bareHost($current), [...$hosts, self::bareHost($target)], true)) {
            $count['skipped']++;
            $this->line("{$label}: {$arrow}: skipped (webhook at " . self::host($current) . ')');
            return;
        }
        if ($dry) {
            $count['would']++;
            $this->line("{$label}: {$arrow}: would repoint");
            return;
        }
        $res = $gw->connect($page);
        if (($res['status'] ?? null) !== 'ok') {
            $count['failed']++;
            $this->line("{$label}: {$arrow}: failed (" . ($res['error'] ?? $res['status'] ?? '?') . ')');
            return;
        }
        // Read back from the gateway, as retest does: the webhook must now be the target.
        $back = $gw->probe($pageId, $gw->token($page), $page);
        $now = ($back['status'] ?? null) === 'ok' && $back['webhook'] !== null ? rtrim((string) $back['webhook'], '/') : null;
        if ($now === $target) {
            $count['ok']++;
            $this->line("{$label}: {$arrow}: ok");
        } else {
            $count['mismatch']++;
            $this->line("{$label}: {$arrow}: mismatch (" . (($back['status'] ?? null) === 'ok' ? 'webhook at ' . (self::host($now) ?? 'none') : 'read back failed: ' . ($back['error'] ?? $back['status'] ?? '?')) . ')');
        }
    }

    /**
     * The company's gateway pages: [page, gateway, page id] for each active token row of a set-up gateway, one per page
     * (any spelling) and gateway, sorted by page name.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private function pages(PageSettings $settings, string $co): array
    {
        $out = [];
        $gateways = Gateways::setUpList();
        if ($gateways === []) return [];
        foreach (PageSetting::whereIn('provider', $gateways)->where('key', 'token')->where('active', true)->orderBy('page_name')->get(['page_name', 'provider']) as $s) {
            $page = (string) $s->page_name;
            if (Company::ofPage($page) !== $co || $settings->get($page, (string) $s->provider, 'token') === null) continue;
            $out[$settings->pageKey($page) . "\0" . $s->provider] ??= [$page, (string) $s->provider, trim((string) $settings->get($page, 'botcake', 'page_id'))];
        }
        ksort($out);

        return $out;
    }

    private static function host(?string $url): ?string
    {
        return $url === null ? null : (parse_url($url, PHP_URL_HOST) ?: $url);
    }
}
