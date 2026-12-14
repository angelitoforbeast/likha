<?php

namespace App\Console\Commands;

use App\Services\BotcakeClient;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Console\Command;
use Throwable;

/**
 * Spec 378: after a company moves to another address, points the "Chat to site" card of each of its Botcake pages'
 * Default Reply at the company's chat URL (Company::siteUrlOf($page) . '/api/botcake/chat', as BotcakeChatBlock builds
 * it). A Botcake page is a page of the company with a Botcake page ID and token.
 *
 * Per page, with the page's own token: GET /default_reply/content. A chat card is a json_api card whose URL path is
 * /api/botcake/chat on a host of this app (Company::siteHosts) or the target. None: "skipped" (no chat block, or the
 * Default Reply calls another site only; another site's card is never rewritten). Every chat card already the target:
 * "already". Else only those cards' URL is changed (the other blocks, the X-Chat-Key header and the body stay as read) and
 * the content is written back (POST /default_reply/content), then read back: "ok" when every chat card is the target with
 * its key as written and Botcake's published flag is as it was before, else "mismatch". --dry-run only reads.
 *
 * On/Off is never changed: no publish call (POST /default_reply) and no chatbot.active row, so a page that is Off stays
 * Off (unlike BotcakeChatBlock::turnOn and botcake:chat-setup, which publish and turn the page On). Each line shows the
 * page's On/Off here (chatbot.active '0' = Off). Review fix 3: a page whose published flag can't be read before the write
 * is "failed" and not written; the first page whose flag reads back changed (or unreadable) stops the whole run, so one
 * bad write can't flip every page. A 429 from Botcake (after the client's retries) stops the run too. A stopped run
 * prints the --page list to resume with and exits 1. 378b: once a page is written, any stop on it (a published change,
 * a 429 on the read back, an exception) resumes from the next page and says to verify that page by hand; a 429 before
 * the write resumes from the page itself.
 *
 * Runs as --company (RunsForCompany). --page (repeatable, a page name or its Botcake page ID) limits the run to those
 * pages. A short sleep between pages (--sleep-ms, at least 200). A failed page is reported and the others go on; the exit code is a
 * failure when any page failed, did not read back (mismatch) or was named with --page but is no Botcake page of the
 * company. Safe to run again: pages already pointed are skipped.
 */
class BotcakeRepointChat extends Command
{
    use \App\Console\Concerns\RunsForCompany;
    use \App\Console\Concerns\RepointRun;

    private const PATH = '/api/botcake/chat';

    protected $signature = 'botcake:repoint-chat
        {--page=* : Only this page (its name or Botcake page ID); repeat for more. Default: every Botcake page of the company}
        {--dry-run : List each page with its current and target host and its On/Off; write nothing}
        {--sleep-ms=500 : Wait between pages, in milliseconds (at least 200)}';

    protected $description = 'Point the "Chat to site" card of each of the company\'s Botcake pages at the company\'s address, keeping On/Off (spec 378)';

    public function handle(PageSettings $settings): int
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
                $hit = array_filter($pages, fn ($p) => $settings->pageKey($p[0]) === $settings->pageKey($n) || $p[1] === $n);
                if ($hit === []) {
                    $count['failed']++;
                    $this->line("{$n}: failed (not a Botcake page of {$co})");
                }
                foreach ($hit as $k => $p) $picked[$k] = $p;
            }
            ksort($picked);
            $pages = $picked;
        }
        $pages = array_values($pages);
        $stop = null;

        foreach ($pages as $i => [$page, $pageId]) {
            if ($i > 0) usleep($sleep * 1000);
            $label = $page . ' [' . ($settings->get($page, 'chatbot', 'active') === '0' ? 'Off' : 'On') . ']';
            $this->limited = false;
            $this->written = false;
            try {
                [$key, $text, $halt] = $this->one($settings, $page, $pageId, $dry) + [2 => null];
                $count[$key]++;
                $this->line("{$label}: {$text}");
            } catch (Throwable $e) {
                report($e);
                $count['failed']++;
                $this->line("{$label}: failed (" . class_basename($e) . ')');
                // 378b fix 2: an exception once the page is written stops the run (its state is not known).
                $halt = $this->written ? 'an error after the write (' . class_basename($e) . ')' : null;
            }
            // Review fixes: a 429 before the write stops the run at this page (not written: resume from it). Once the page
            // is written, a change of the published flag, a 429 (378b fix 1) or an exception stops it after this page
            // (resume from the next one) and asks for the page to be checked by hand, so one bad write can't flip every page.
            if ($this->written && ($halt !== null || $this->limited)) {
                $stop = $this->stopLine($halt ?? 'Botcake answered 429 (too many requests) after the write', $page, array_map(fn ($p) => $p[0], array_slice($pages, $i + 1)), true);
            } elseif ($this->limited) {
                $stop = $this->stopLine('Botcake answered 429 (too many requests)', $page, array_map(fn ($p) => $p[0], array_slice($pages, $i)));
            } elseif ($halt !== null) {
                $stop = $this->stopLine($halt, $page, array_map(fn ($p) => $p[0], array_slice($pages, $i + 1)), true);
            }
            if ($stop !== null) break;
        }

        if ($stop !== null) $this->error($stop);
        $this->info($co . ': ' . ($dry ? $count['would'] . ' to repoint, ' : $count['ok'] . ' ok, ' . $count['mismatch'] . ' mismatch, ')
            . $count['already'] . ' already, ' . $count['skipped'] . ' skipped, ' . $count['failed'] . ' failed.');

        return $stop !== null || $count['failed'] + $count['mismatch'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** A 429 (after the client's own retries) was met on the page being done. */
    private bool $limited = false;

    /** 378b: the content of the page being done was written (a stop after it resumes from the next page). */
    private bool $written = false;

    /**
     * One page. @return array{0: string, 1: string, 2?: string} [count key, the rest of the line, why the run stops after
     * this page]
     */
    private function one(PageSettings $settings, string $page, string $pageId, bool $dry): array
    {
        $token = trim((string) $settings->get($page, 'botcake', 'token'));
        $client = app(BotcakeClient::class); // new per page: its own rate and retry
        $call = function (string $method, string $path, array $data = []) use ($client, $token): array {
            $r = $client->call($method, $path, $data, $token);
            if ($r['http'] === 429) $this->limited = true;

            return $r;
        };
        $path = '/pages/' . rawurlencode($pageId);
        $target = Company::siteUrlOf($page) . self::PATH;
        $hosts = array_values(array_unique([...Company::siteHosts(), self::bareHost($target)]));

        $r = $call('GET', $path . '/default_reply/content');
        if (!self::ok($r) || !is_array($r['body']['blocks'] ?? null)) return ['failed', 'failed (' . self::why('read the Default Reply', $r) . ')'];
        $blocks = $r['body']['blocks'];
        $cards = self::chatCards($blocks, $hosts);
        if ($cards === []) {
            $other = array_map(fn ($c) => self::host($c['config']['url']), self::jsonApiCards($blocks));

            return ['skipped', 'skipped (no chat block of this app' . ($other !== [] ? '; it calls ' . implode(', ', array_unique($other)) : '') . ')'];
        }
        $old = collect($cards)->first(fn ($c) => $c['config']['url'] !== $target);
        $arrow = self::host(($old ?? $cards[0])['config']['url']) . ' -> ' . self::host($target);
        if ($old === null) return ['already', "{$arrow}: already"];
        if ($dry) return ['would', "{$arrow}: would repoint"];

        // Review fix 3: without the published flag before, a change could not be seen: the page is not written.
        $p = $call('GET', $path . '/default_reply');
        $published = self::publishedFrom($p);
        if ($published === null) return ['failed', "{$arrow}: failed (" . self::why('read whether the Default Reply is published', $p) . ')'];
        $new = self::rewrite($blocks, $hosts, $target);
        $w = $call('POST', $path . '/default_reply/content', ['name' => (string) ($r['body']['name'] ?? 'Default reply'), 'blocks' => $new]);
        if (!self::ok($w)) return ['failed', "{$arrow}: failed (" . self::why('write the Default Reply', $w) . ')'];
        $this->written = true;

        // Read back: Botcake's published flag did not move (else the run stops), and every chat card is the target with
        // the key as written.
        $now = self::publishedFrom($call('GET', $path . '/default_reply'));
        if ($this->limited) return ['mismatch', "{$arrow}: mismatch (Botcake answered 429 on the read back)", 'Botcake answered 429 (too many requests) after the write'];
        if ($now !== $published) {
            return ['mismatch', "{$arrow}: mismatch (Botcake published changed from " . self::onOff($published) . ' to ' . self::onOff($now) . ')', "Botcake's published flag changed"];
        }
        $back = $call('GET', $path . '/default_reply/content');
        if ($this->limited) return ['mismatch', "{$arrow}: mismatch (Botcake answered 429 on the read back)", 'Botcake answered 429 (too many requests) after the write'];
        if (!self::ok($back) || !is_array($back['body']['blocks'] ?? null)) return ['mismatch', "{$arrow}: mismatch (read back failed: " . self::why('read the Default Reply', $back) . ')'];
        $want = array_map(fn ($c) => [$target, self::chatKey($c)], self::chatCards($new, $hosts));
        $got = array_map(fn ($c) => [$c['config']['url'], self::chatKey($c)], self::chatCards($back['body']['blocks'], $hosts));
        if ($got !== $want) {
            $stray = collect($got)->first(fn ($g) => $g[0] !== $target);

            return ['mismatch', "{$arrow}: mismatch (" . ($stray !== null ? 'block calls ' . self::host($stray[0]) : 'chat block changed') . ')'];
        }

        return ['ok', "{$arrow}: ok"];
    }

    /**
     * The company's Botcake pages: [page, Botcake page ID] for each page with a Botcake page ID and token, sorted by name.
     * @return array<string, array{0: string, 1: string}>
     */
    private function pages(PageSettings $settings, string $co): array
    {
        $out = [];
        foreach ($settings->allCompaniesPagesWith('botcake', ['page_id', 'token']) as $page) {
            $page = (string) $page;
            if (Company::ofPage($page) !== $co) continue;
            $id = trim((string) $settings->get($page, 'botcake', 'page_id'));
            if ($id === '' || trim((string) $settings->get($page, 'botcake', 'token')) === '') continue;
            $out[$settings->pageKey($page)] ??= [$page, $id];
        }
        ksort($out);

        return $out;
    }

    /** @return array<int, array> each json_api card (with a string config.url), anywhere in the blocks */
    private static function jsonApiCards(array $node, int $depth = 0): array
    {
        if ($depth > 12) return [];
        $out = [];
        if (self::isJsonApi($node)) $out[] = $node;
        foreach ($node as $child) if (is_array($child)) array_push($out, ...self::jsonApiCards($child, $depth + 1));

        return $out;
    }

    /** @return array<int, array> the json_api cards that call this app's chat URL (path /api/botcake/chat on one of $hosts) */
    private static function chatCards(array $blocks, array $hosts): array
    {
        return array_values(array_filter(self::jsonApiCards($blocks), fn ($c) => self::isChat($c, $hosts)));
    }

    /** The blocks with only the URL of each chat card set to $target; everything else as read. */
    private static function rewrite(array $node, array $hosts, string $target, int $depth = 0): array
    {
        if ($depth > 12) return $node;
        if (self::isJsonApi($node) && self::isChat($node, $hosts)) $node['config']['url'] = $target;
        foreach ($node as $k => $child) if (is_array($child)) $node[$k] = self::rewrite($child, $hosts, $target, $depth + 1);

        return $node;
    }

    private static function isJsonApi(array $node): bool
    {
        return ($node['plugin_id'] ?? null) === 'json_api' && is_string($node['config']['url'] ?? null);
    }

    private static function isChat(array $card, array $hosts): bool
    {
        $url = (string) $card['config']['url'];

        return rtrim((string) parse_url($url, PHP_URL_PATH), '/') === self::PATH && in_array(self::bareHost($url), $hosts, true);
    }

    private static function chatKey(array $card): ?string
    {
        foreach (is_array($card['headers'] ?? null) ? $card['headers'] : [] as $h) {
            if (is_array($h) && ($h['key'] ?? null) === 'X-Chat-Key') return is_string($h['value'] ?? null) ? $h['value'] : null;
        }

        return null;
    }

    private static function publishedFrom(array $r): ?bool
    {
        $v = is_array($r['body']) ? ($r['body']['settings']['is_published'] ?? null) : null;

        return self::ok($r) && is_bool($v) ? $v : null;
    }

    private static function onOff(?bool $v): string
    {
        return $v === null ? 'unknown' : ($v ? 'on' : 'off');
    }

    private static function ok(array $r): bool
    {
        return $r['http'] >= 200 && $r['http'] < 300 && !(is_array($r['body']) && ($r['body']['success'] ?? null) === false);
    }

    /** Botcake's answer in plain English, no token. */
    private static function why(string $what, array $r): string
    {
        $msg = BotcakeClient::messageText($r['body']);

        return "could not {$what}: " . ($r['http'] === 0 ? 'Botcake did not answer' : ($msg !== '' ? 'Botcake said "' . mb_substr($msg, 0, 120) . '"' : 'Botcake refused it')) . " (HTTP {$r['http']})";
    }

    private static function host(string $url): string
    {
        return (string) (parse_url($url, PHP_URL_HOST) ?: $url);
    }
}
