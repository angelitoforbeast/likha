<?php

namespace Tests\Feature\Company;

use App\Support\CompanySetting;

/**
 * Spec 368 scan (plan section 3): the methods under app/ that read a company table without going through the Company
 * helpers. No database. Used by CompanyScanTest against scan-allow.php.
 *
 * Spec 368c (#23): a method of any name is scanned (a method named `list` was skipped before); the models of the
 * company tables without a company scope (BotcakeMessage, ChatblastBroadcast, …) count as reads; a model that uses
 * BelongsToCompany is filtered by its own scope, so reading through it counts as filtered unless the method drops the
 * scope (withoutGlobalScope).
 */
final class CompanyReadScan
{
    public const DIRS = ['app/Http/Controllers', 'app/Services', 'app/Jobs', 'app/Console/Commands', 'app/Support'];

    /** Tables (and their models) that belong to a company. chatbot_* except the shared flow/sequence tables. */
    private const TABLES = '/\b(?:macro_output|likha_orders|chatbot_(?!flows\b|flow_versions\b|sequences\b|sequence_steps\b)[a-z_]+|botcake_[a-z_]+'
        . '|ads_manager[a-z_]*|ad_[a-z_]+|offline_ads|payment_activity_ads_manager|from_jnts[a-z_0-9]*|jnt_[a-z_]+|order_encodes'
        . '|page_item_settings[a-z_]*|page_day_[a-z_]+|cpp_snapshots|daily_page_primary_item|cogs[a-z_]*|item_[a-z_]+|supply_[a-z_]+'
        . '|suppliers|nexus_stock_ins|chatblast_campaigns)\b/';

    private const MODELS = '/\b(?:MacroOutput|LikhaOrder|OrderEncode|Cogs|CogsCeo|Item[A-Z]\w*|Supply[A-Z]\w*|Supplier|AdAccount|JntAccount|JntShipment|ChatblastCampaign|FromJnt\w*|OfflineAd|PaymentActivity\w*'
        . '|BotcakeMessage|ChatblastBroadcast)::/';

    /**
     * Spec 368d (slice C): OrderPages (app/Services/OrderEncode) is the order helper over Company: scope() is
     * Company::scope with one company and adds the order's macro_output_pages row with more; companyOf() / ensure() /
     * ensurePageName() / deleteAll() likewise. A read through it counts as filtered. Spec 368i: CompanyView (the viewer's
     * company, or every company for the owner, over OrderPages and Company) likewise. Spec 368m: PageRows (the page-level
     * tables' host_scope helper over Company::scopeHost) likewise.
     */
    private const HELPER = '/\b(?:Company|CompanySetting|CompanyConfig|OrderPages|CompanyView|PageRows)::/';

    /** @return list<string> "app/…/File.php::method" of every method that reads a company table without a Company helper */
    public static function unfiltered(string $root): array
    {
        $settingKeys = '/[\'"](?:' . implode('|', array_map(fn ($k) => preg_quote($k, '/'), CompanySetting::KEYS)) . ')[\'"]/';
        $scoped = self::scopedModels($root);
        $scopedRe = $scoped === [] ? null : '/\b(?:' . implode('|', $scoped) . ')::/';
        $out = [];
        foreach (self::DIRS as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->getExtension() !== 'php') continue;
                $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($root) + 1));
                if (str_starts_with($rel, 'app/Support/Company')) continue;
                foreach (self::methods((string) file_get_contents($f->getPathname())) as $name => $body) {
                    // A read through a model with the company scope is filtered, unless the method drops the scope.
                    if ($scopedRe !== null && !preg_match('/withoutGlobalScopes?\b/', $body)) $body = (string) preg_replace($scopedRe, '', $body);
                    $reads = preg_match(self::TABLES, $body) || preg_match(self::MODELS, $body) || preg_match($settingKeys, $body);
                    if ($reads && !preg_match(self::HELPER, $body)) $out[] = $rel . '::' . $name;
                }
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /** @return list<string> the class names of app/Models that use BelongsToCompany */
    public static function scopedModels(string $root): array
    {
        $out = [];
        foreach (glob($root . '/app/Models/*.php') ?: [] as $file) {
            if (preg_match('/^\s*use\s+\\\\?(?:App\\\\Models\\\\Concerns\\\\)?BelongsToCompany\s*;/m', (string) file_get_contents($file))) {
                $out[] = basename($file, '.php');
            }
        }
        sort($out);

        return $out;
    }

    /** @return array<string, string> method name => its code (comments removed) */
    private static function methods(string $src): array
    {
        $tokens = token_get_all($src);
        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
            if ($j < $n && $tokens[$j] === '&') { // function &name()
                $j++;
                while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
            }
            // A method name may be a keyword (list, print, …): any word token. A closure has '(' here: part of its method.
            if ($j >= $n || !is_array($tokens[$j]) || !preg_match('/^[A-Za-z_]\w*$/', $tokens[$j][1])) continue;
            $name = $tokens[$j][1];
            while ($j < $n && $tokens[$j] !== '{' && $tokens[$j] !== ';') $j++;
            if ($j >= $n || $tokens[$j] === ';') continue; // abstract / interface
            $depth = 0;
            $body = '';
            for (; $j < $n; $j++) {
                $t = $tokens[$j];
                if (is_array($t)) {
                    if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue;
                    $body .= $t[1];
                    if ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) $depth++;
                    continue;
                }
                $body .= $t;
                if ($t === '{') $depth++;
                if ($t === '}' && --$depth === 0) break;
            }
            $out[$name] = ($out[$name] ?? '') . $body;
            $i = $j;
        }

        return $out;
    }
}
