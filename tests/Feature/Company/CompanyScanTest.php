<?php

namespace Tests\Feature\Company;

use App\Support\CompanySetting;
use PHPUnit\Framework\TestCase;

/**
 * Spec 368 scan, no database:
 * - Done when 2: no request host, APP_URL or "incepxion" host check outside the Company helper and the listed infrastructure.
 * - S-368.D: no per-company app_settings key is read or written raw (without CompanySetting::readKey/writeKey).
 * - Amendment 368-1: no company literal in app/.
 */
class CompanyScanTest extends TestCase
{
    /** Infrastructure lines allowed to read APP_URL (they address this server, not a company). */
    private const SITE_ALLOW = [
        'app/Support/Company.php',
        'app/Support/CompanyConfig.php',                       // names APP_URL among the env lines kept per server
        'app/Services/SiteRead/SiteIdentity.php',              // 357 signed read API answers for the server (cutover spec)
        'app/Services/Chatbot/ChatbotConnections.php',         // which webhook address is ours
        'app/Services/Chatbot/ChatbotSequences.php',           // per-server id prefix
        'app/Services/Chatbot/Gateways.php',                   // our events webhook URL
        'app/Services/BotcakeChatBlock.php',                   // our chat API URL
        'app/Http/Controllers/ChatblastChatController.php',    // our chat API URL
        'app/Support/PlatformHost.php',                        // amendments 441-1/441-2: is this request on the platform's own host (Company::url of the server's company)
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return iterable<string, string> relative path => source */
    private static function files(string $dir): iterable
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') continue;
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(self::root()) + 1));
            yield $rel => (string) file_get_contents($f->getPathname());
        }
    }

    public function test_no_site_check_outside_the_company_helper_and_infrastructure(): void
    {
        $bad = [];
        foreach (self::files('app') as $rel => $src) {
            if (in_array($rel, self::SITE_ALLOW, true)) continue;
            foreach (preg_split('/\R/', $src) as $i => $line) {
                if (preg_match('/^\s*(\*|\/\/|\/\*)/', $line)) continue;
                if (preg_match("/getHost\\(\\)|str_contains\\([^)]*incepxion|APP_URL|config\\('app\\.url'\\)/", $line)) $bad[] = $rel . ':' . ($i + 1) . ': ' . trim($line);
            }
        }
        $this->assertSame([], $bad);
    }

    public function test_no_per_company_setting_is_read_or_written_raw(): void
    {
        $bad = [];
        foreach (self::files('app') as $rel => $src) {
            if (str_ends_with($rel, 'Support/CompanySetting.php') || str_ends_with($rel, 'Models/AppSetting.php')) continue;
            // Constants of this file whose value is a per-company key.
            $consts = [];
            if (preg_match_all("/const\\s+([A-Z_]+)\\s*=\\s*'([^']+)'/", $src, $m, PREG_SET_ORDER)) {
                foreach ($m as $c) if (CompanySetting::scoped($c[2])) $consts[] = $c[1];
            }
            $keyExpr = "(?:'(?:" . implode('|', array_map(fn ($k) => preg_quote($k, '/'), CompanySetting::KEYS)) . ")'"
                . ($consts ? '|(?:self|static|[A-Z][A-Za-z]+)::(?:' . implode('|', $consts) . ')' : '') . ')';
            if (preg_match_all("/(?:where\\('key',|whereIn\\('key',\\s*\\[|'key'\\s*=>)\\s*{$keyExpr}/", $src, $hits, PREG_OFFSET_CAPTURE)) {
                foreach ($hits[0] as [$text, $off]) $bad[] = $rel . ':' . (substr_count(substr($src, 0, $off), "\n") + 1) . ': ' . $text;
            }
        }
        $this->assertSame([], $bad);
    }
    /** Plan section 3: every method that reads a company table goes through the Company helpers or is on the allow list. */
    public function test_no_new_unfiltered_read_of_a_company_table(): void
    {
        require_once __DIR__ . '/CompanyReadScan.php';
        $found = CompanyReadScan::unfiltered(self::root());
        // Spec 381: the per-statement sites reviewed in spec 381 (triage seeds and the sites 381 added) are in their own file.
        $allow = (require __DIR__ . '/scan-allow.php') + (require __DIR__ . '/scan-allow-381.php');

        // Spec 380: a site is "file::method@table"; a key "file::method" (from before 380) covers every table of the method.
        $method = fn (string $site) => explode('@', $site, 2)[0];
        $new = array_values(array_filter($found, fn ($s) => !isset($allow[$s]) && !isset($allow[$method($s)])));
        $stale = array_values(array_filter(array_keys($allow), fn ($k) => str_contains($k, '@')
            ? !in_array($k, $found, true)
            : !in_array($k, array_map($method, $found), true)));
        $this->assertSame([], $new, 'new unfiltered reads: use a row scope on the statement, or add a reviewed reason to scan-allow.php');
        $this->assertSame([], $stale, 'converted methods: remove them from scan-allow.php so the list only shrinks');
    }

    /** Spec 381 S-381.6: every allow entry carries a reason, and no key is in both allow files. */
    public function test_S_381_6_every_scan_allow_entry_has_a_reason(): void
    {
        $old = require __DIR__ . '/scan-allow.php';
        $new = require __DIR__ . '/scan-allow-381.php';
        $this->assertSame([], array_keys(array_filter($old + $new, fn ($r) => !is_string($r) || mb_strlen(trim($r)) < 10)), 'entries without a reason');
        $this->assertSame([], array_keys(array_intersect_key($old, $new)), 'keys in both allow files');
    }

    /** Spec 381 S-381.6: a method that asks Company::current() but reads from_jnts unscoped on another statement is flagged. */
    public function test_S_381_6_an_unscoped_statement_beside_company_current_is_flagged(): void
    {
        require_once __DIR__ . '/CompanyReadScan.php';
        $ctx = CompanyReadScan::context(self::root());
        $src = <<<'PHP'
<?php
class Probe381
{
    public function leaky(): array
    {
        $co = \App\Support\Company::current();
        $rows = DB::table('from_jnts')->where('status', 'Delivered')->get();

        return [$co, $rows];
    }

    public function scoped(): array
    {
        return \App\Services\Jnt\JntRows::scope(DB::table('from_jnts'))->where('status', 'Delivered')->get()->all();
    }
}
PHP;
        $this->assertSame(['leaky@from_jnts'], CompanyReadScan::scanSource($src, $ctx));
    }

    /**
     * Amendment 368-1: no code names a company. A string in app/ may not hold a company slug as a word, nor a company's
     * site address; the companies are app_settings rows (written first by the 368 seed migration). The only words left
     * are the product name "Likha" (the app itself, the same on every company's server): feature names, stored keys,
     * protocol and event names, and screen text. Each is listed here; a new one fails.
     */
    private const PRODUCT_NAME = [
        // The Likha sheet import (a feature): its command argument, schedule kind, cache key, run summary and screen text.
        'app/Console/Commands/NightImport.php' => ['night:import {kind : macro|likha} {slot : 1|2}', 'Start the night macro or Likha import (one step per night and kind)', 'likha', 'Usage: night:import {macro|likha} {1|2}'],
        'app/Services/Imports/LikhaImportStarter.php' => ['import-start:likha'],
        'app/Services/NightRunSummary.php' => ['Likha import', 'likha'],
        'app/Services/NightAstraRun.php' => ['an import was still running (Likha)'],
        'app/Jobs/ImportLikhaFromGoogleSheet.php' => ['daily_page_primary_item recompute after Likha import failed (non-fatal): '],
        'app/Http/Controllers/GsheetGroupController.php' => ['likha'],                      // JSON key of the Likha sheet URL
        'app/Jobs/DeleteGsheetRowsJob.php' => ['Likha'],                                     // which sheet of the group (log label)
        // The Likha encode (the app's own encoder) compared with the sheet and the final order: column names and screen text.
        'app/Console/Commands/OrderEncodeBacktest.php' => ['Likha'],
        'app/Console/Commands/OrderEncodeCompareFinal.php' => ['Compare the Likha encode of imported orders with the final order in macro_output'],
        'app/Http/Controllers/OrderEncodeController.php' => ['likha'],
        'app/Http/Controllers/OrderEncodeFinalController.php' => ['likha'],
        'app/Services/OrderEncode/FlowHook.php' => ['encoded in Likha'],
        'app/Services/OrderEncode/LiveOrder.php' => ['Likha encode'],
        // Stored keys and protocol names of the app: nav item key, flow field source, hold reason, gateway message refs,
        // push tags, Astra chat stream events, the Botcake token compare.
        'app/Models/NavLink.php' => ['likha', 'Likha'],
        'app/Services/NavIconGuesser.php' => ['likha'],
        'app/Services/Chatbot/FlowFields.php' => ['likha'],
        'app/Services/Chatbot/ForbeastWatch.php' => ['likha', 'held: Likha ingest lag '],
        'app/Services/Chatbot/ChatbotProvider.php' => ['likha-'],
        'app/Services/Chatbot/GatewayFailover.php' => ['likha-p-', 'likha-fb-'],
        'app/Services/Chat/ChatPush.php' => ['likha-chat-'],
        'app/Http/Controllers/AstraChatController.php' => ['likha.start', 'likha.notice', 'likha.saved'],
        'app/Services/BotcakeAccounts.php' => ['likha'],
        // Help text: an example of a gateway route name (the names come from GATEWAY_URLS), asserted by ShowRealRouteTest.
        'app/Http/Controllers/ChatbotFlowController.php' => ['which bot carries this chat: Botcake, Forbeast, or the page\'s gateway address (e.g. Incepxion)'],
        // Screen and log text naming the app.
        'app/Http/Controllers/BotcakeAccountController.php' => ['Nothing to update: every page in Likha matches.'],
        'app/Http/Controllers/ChecklistAiFollowupController.php' => [' in Likha Chat.'],
        'app/Http/Controllers/JntShipmentController.php' => ['Cancel via Likha UI'],
        'app/Services/Chatbot/ChatbotSheet.php' => ['Likha Chatbot'],
        'app/Services/Chatbot/ForbeastSendHealth.php' => ['Likha: oldest pending Forbeast reply '],
        'app/Services/Chatbot/ProblemsPanel.php' => [' answered by both CBB and the Likha bot'],
        'app/Services/Chatbot/TestOutbox.php' => ['Share it with the Likha service account as Editor, then try again.'],
    ];

    public function test_S_368_1_no_company_literal_in_app(): void
    {
        $found = [];
        foreach (self::files('app') as $rel => $src) {
            foreach (token_get_all($src) as $t) {
                if (!is_array($t) || !in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) continue;
                if (!preg_match('/\b(likha|incepxion)\b|likhaaitech|incepxion\.pro/i', $t[1])) continue;
                $value = stripslashes(trim($t[1], "'\""));
                if (!in_array($value, self::PRODUCT_NAME[$rel] ?? [], true)) $found[] = $rel . ':' . $t[2] . ': ' . $value;
            }
        }
        $this->assertSame([], $found, 'a company in code: read it from the company rows (App\Support\Company)');
    }
}
