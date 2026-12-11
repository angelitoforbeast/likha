<?php

namespace Tests\Feature\Company;

use App\Support\CompanySetting;

/**
 * Spec 368 scan (plan section 3): the methods under app/ that read a company table without going through the Company
 * helpers. No database. Used by CompanyScanTest against scan-allow.php.
 */
final class CompanyReadScan
{
    public const DIRS = ['app/Http/Controllers', 'app/Services', 'app/Jobs', 'app/Console/Commands', 'app/Support'];

    /** Tables (and their models) that belong to a company. chatbot_* except the shared flow/sequence tables. */
    private const TABLES = '/\b(?:macro_output|likha_orders|chatbot_(?!flows\b|flow_versions\b|sequences\b|sequence_steps\b)[a-z_]+|botcake_[a-z_]+'
        . '|ads_manager[a-z_]*|ad_[a-z_]+|offline_ads|payment_activity_ads_manager|from_jnts[a-z_0-9]*|jnt_[a-z_]+|order_encodes'
        . '|page_item_settings[a-z_]*|page_day_[a-z_]+|cpp_snapshots|daily_page_primary_item|cogs[a-z_]*|item_[a-z_]+|supply_[a-z_]+'
        . '|suppliers|nexus_stock_ins|chatblast_campaigns)\b/';

    private const MODELS = '/\b(?:MacroOutput|LikhaOrder|OrderEncode|Cogs|CogsCeo|Item[A-Z]\w*|Supply[A-Z]\w*|Supplier|AdAccount|JntAccount|JntShipment|ChatblastCampaign|FromJnt\w*|OfflineAd|PaymentActivity\w*)::/';

    private const HELPER = '/\b(?:Company|CompanySetting|CompanyConfig)::/';

    /** @return list<string> "app/…/File.php::method" of every method that reads a company table without a Company helper */
    public static function unfiltered(string $root): array
    {
        $settingKeys = '/[\'"](?:' . implode('|', array_map(fn ($k) => preg_quote($k, '/'), CompanySetting::KEYS)) . ')[\'"]/';
        $out = [];
        foreach (self::DIRS as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->getExtension() !== 'php') continue;
                $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($root) + 1));
                if (str_starts_with($rel, 'app/Support/Company')) continue;
                foreach (self::methods((string) file_get_contents($f->getPathname())) as $name => $body) {
                    $reads = preg_match(self::TABLES, $body) || preg_match(self::MODELS, $body) || preg_match($settingKeys, $body);
                    if ($reads && !preg_match(self::HELPER, $body)) $out[] = $rel . '::' . $name;
                }
            }
        }
        sort($out);

        return array_values(array_unique($out));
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
            if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) continue; // a closure: part of its method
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
