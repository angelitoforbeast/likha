<?php

namespace Tests\Feature\Company;

use App\Support\CompanySetting;
use PHPUnit\Framework\TestCase;

/**
 * Spec 368 scan, no database:
 * - Done when 2: no request host, APP_URL or "incepxion" host check outside the Company helper and the listed infrastructure.
 * - S-368.D: no per-company app_settings key is read or written raw (without CompanySetting::readKey/writeKey).
 */
class CompanyScanTest extends TestCase
{
    /** Infrastructure lines allowed to read APP_URL (they address this server, not a company). */
    private const SITE_ALLOW = [
        'app/Support/Company.php',
        'app/Services/SiteRead/SiteIdentity.php',              // 357 signed read API answers for the server (cutover spec)
        'app/Services/Chatbot/ChatbotConnections.php',         // which webhook address is ours
        'app/Services/Chatbot/ChatbotSequences.php',           // per-server id prefix
        'app/Services/Chatbot/Gateways.php',                   // our events webhook URL
        'app/Services/BotcakeChatBlock.php',                   // our chat API URL
        'app/Http/Controllers/ChatblastChatController.php',    // our chat API URL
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
        $allow = require __DIR__ . '/scan-allow.php';

        $this->assertSame([], array_values(array_diff($found, array_keys($allow))), 'new unfiltered reads: use Company:: or add a reviewed reason to scan-allow.php');
        $this->assertSame([], array_values(array_diff(array_keys($allow), $found)), 'converted methods: remove them from scan-allow.php so the list only shrinks');
    }
}
