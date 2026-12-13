<?php

namespace App\Console\Commands;

use App\Models\PageSetting;
use App\Services\Chatbot\ForbeastPageSetup;
use App\Services\Chatbot\Gateways;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Console\Command;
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
 * Runs as --company (RunsForCompany). A short sleep between pages (--sleep-ms) keeps it under the gateway's rate. A
 * failed page is reported and the others go on; the exit code is a failure when any page failed, did not read back as
 * the target (mismatch) or was named with --page but is no gateway page of the company. Safe to run again: pages already
 * pointed are skipped.
 */
class ForbeastRepointWebhooks extends Command
{
    use \App\Console\Concerns\RunsForCompany;

    protected $signature = 'forbeast:repoint-webhooks
        {--page=* : Only this page (its name or page id); repeat for more. Default: every gateway page of the company}
        {--dry-run : List each page with its current and target host; write nothing}
        {--sleep-ms=500 : Wait between pages, in milliseconds}';

    protected $description = 'Point the gateway events webhook of each of the company\'s gateway pages at the company\'s events URL (spec 378)';

    public function handle(PageSettings $settings, ForbeastPageSetup $setup): int
    {
        $co = Company::current();
        $dry = (bool) $this->option('dry-run');
        $sleep = max(0, (int) $this->option('sleep-ms'));
        $count = ['ok' => 0, 'mismatch' => 0, 'already' => 0, 'failed' => 0, 'would' => 0];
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
        $first = true;

        foreach ($pages as [$page, $gateway, $pageId]) {
            if (!$first && $sleep > 0) usleep($sleep * 1000);
            $first = false;
            $gw = $setup->on($gateway);
            $target = Gateways::eventsUrl($gateway, $page);
            $label = $page . ' [' . $gateway . ']';
            try {
                $p = $gw->probe($pageId, $gw->token($page), $page);
                if ($p['status'] !== 'ok') {
                    $count['failed']++;
                    $this->line("{$label}: failed (" . ($p['error'] ?? $p['status']) . ')');
                    continue;
                }
                $current = $p['webhook'] === null ? null : rtrim((string) $p['webhook'], '/');
                $arrow = (self::host($current) ?? 'none') . ' -> ' . self::host($target);
                if ($current === $target) {
                    $count['already']++;
                    $this->line("{$label}: {$arrow}: already");
                    continue;
                }
                if ($dry) {
                    $count['would']++;
                    $this->line("{$label}: {$arrow}: would repoint");
                    continue;
                }
                $res = $gw->connect($page);
                if (($res['status'] ?? null) !== 'ok') {
                    $count['failed']++;
                    $this->line("{$label}: {$arrow}: failed (" . ($res['error'] ?? $res['status'] ?? '?') . ')');
                    continue;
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
            } catch (Throwable $e) {
                report($e);
                $count['failed']++;
                $this->line("{$label}: failed (" . class_basename($e) . ')');
            }
        }

        $this->info($co . ': ' . ($dry ? $count['would'] . ' to repoint, ' : $count['ok'] . ' ok, ' . $count['mismatch'] . ' mismatch, ')
            . $count['already'] . ' already, ' . $count['failed'] . ' failed.');

        return $count['failed'] + $count['mismatch'] > 0 ? self::FAILURE : self::SUCCESS;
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
