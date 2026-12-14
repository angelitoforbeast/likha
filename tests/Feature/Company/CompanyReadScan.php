<?php

namespace Tests\Feature\Company;

use App\Support\CompanyMove\Catalog;
use App\Support\CompanySetting;

/**
 * Spec 368 scan (plan section 3): the reads of a company table under app/ that do not go through the Company helpers.
 * No database. Used by CompanyScanTest against scan-allow.php.
 *
 * Spec 368c (#23): a method of any name is scanned; the models of the company tables without a company scope count as
 * reads; a model that uses BelongsToCompany is filtered by its own scope, so reading through it counts as filtered unless
 * the method drops the scope (withoutGlobalScope).
 *
 * Spec 380: the check is per statement, not per method. One Company::host() anywhere in a method no longer marks every
 * read in it as filtered: each statement that names a company table carries a row scope on its own chain.
 * - A statement ends at a `;` (or a block brace) outside parentheses, so a query chain and its one-line closures are one
 *   statement. A closure body of two or more statements is checked statement by statement.
 * - Row scopes: Company's row methods (scope, scopeHost, table, deleteAll, the page/id/sender lists, the host_scope
 *   write values), JntRows::, OrderPages::, CompanyView::, PageRows::, and a method of the same file whose body carries
 *   one ($this->scopeAds()). Company::host() / current() count only as the value of a host_scope predicate on the same
 *   statement. CompanySetting:: and CompanyConfig:: no longer count as row scopes (they still cover a setting key).
 * - A statement that starts from a variable a scoped statement assigned is scoped. A statement that assigns a variable
 *   later handed to a row scope (JntRows::scope($q)) is scoped.
 * - The tables: every company table of CompanyMove\Catalog (strategy host, or a pages / page_ids column), plus the
 *   hand-written list of before. The models: the old list plus every app/Models class whose table is one of them.
 *
 * A site is "app/…/File.php::method@table". An allow-list key "file::method" (before 380) covers every table of the method.
 */
final class CompanyReadScan
{
    public const DIRS = ['app/Http/Controllers', 'app/Services', 'app/Jobs', 'app/Console/Commands', 'app/Support'];

    /** The hand-written table list of before 380 (kept: Catalog `copy` tables such as cogs and supply have no page column). */
    private const LEGACY_TABLES = 'macro_output|likha_orders|chatbot_(?!flows\b|flow_versions\b|sequences\b|sequence_steps\b)[a-z_]+|botcake_[a-z_]+'
        . '|ads_manager[a-z_]*|ad_[a-z_]+|offline_ads|payment_activity_ads_manager|from_jnts[a-z_0-9]*|jnt_[a-z_]+|order_encodes'
        . '|page_item_settings[a-z_]*|page_day_[a-z_]+|cpp_snapshots|daily_page_primary_item|cogs[a-z_]*|item_[a-z_]+|supply_[a-z_]+'
        . '|suppliers|nexus_stock_ins|chatblast_campaigns';

    private const LEGACY_MODELS = 'MacroOutput|LikhaOrder|OrderEncode|Cogs|CogsCeo|Item[A-Z]\w*|Supply[A-Z]\w*|Supplier|AdAccount|JntAccount|JntShipment|ChatblastCampaign|FromJnt\w*|OfflineAd|PaymentActivity\w*'
        . '|BotcakeMessage|ChatblastBroadcast';

    /** Company methods that filter or stamp rows by company. */
    private const COMPANY_ROW = 'scope|scopeHost|table|deleteAll|pageOrdersQuery|hostColumns|hostValue|pages|foreignPages|pageIds|foreignPageIds|senders|foreignSenders';

    /** The other helpers over Company: every call is a row scope. */
    private const HELPERS = 'JntRows|OrderPages|CompanyView|PageRows';

    /** @return list<string> the company tables of CompanyMove\Catalog: strategy host, or a pages / page_ids column */
    public static function catalogTables(): array
    {
        $out = [];
        foreach (Catalog::tables() as $t => [$strategy, , , $opt]) {
            if ($strategy === 'host' || !empty($opt['pages']) || !empty($opt['page_ids'])) $out[] = $t;
        }
        sort($out);

        return $out;
    }

    /**
     * The company tables: the Catalog's, plus every Catalog table the hand-written list of before matched (so a column
     * such as item_name or jnt_batch_run_id is not a table).
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        $legacy = '/^(?:' . self::LEGACY_TABLES . ')$/';
        $out = self::catalogTables();
        foreach (array_keys(Catalog::tables()) as $t) {
            if (preg_match($legacy, $t)) $out[] = $t;
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * The regex of a company table named as a table: a quoted name ('macro_output', 'macro_output as mo',
     * 'from_jnts.waybill_number') or a name after FROM / JOIN / INTO / UPDATE / TABLE in raw SQL. Group 1 is the table.
     */
    public static function tablePattern(): string
    {
        $names = array_map(fn ($t) => preg_quote($t, '/'), self::tables());
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));

        return '/(?:[\'"`]|\b(?:from|join|into|update|table)\s+)(' . implode('|', $names) . ')(?=[\'"`\s.,)]|$)/i';
    }

    /** The regex of a read through a company model ("Model::"); the scoped models are left out by the caller. */
    public static function modelPattern(string $root): string
    {
        $tables = self::tables();
        $names = [];
        foreach (glob($root . '/app/Models/*.php') ?: [] as $file) {
            $class = basename($file, '.php');
            if (in_array(self::modelTable($class, (string) file_get_contents($file)), $tables, true)) $names[] = $class;
        }

        return '/\b(?:' . ($names !== [] ? implode('|', $names) . '|' : '') . self::LEGACY_MODELS . ')::/';
    }

    /** A model's table: its $table property, else Eloquent's default (snake plural of the class). */
    private static function modelTable(string $class, string $src): string
    {
        if (preg_match('/\$table\s*=\s*[\'"]([^\'"]+)[\'"]/', $src, $m)) return $m[1];

        return \Illuminate\Support\Str::snake(\Illuminate\Support\Str::pluralStudly($class));
    }

    /** @return list<string> "app/…/File.php::method@table" of every statement that reads a company table without a row scope */
    public static function unfiltered(string $root): array
    {
        $ctx = self::context($root);
        $out = [];
        foreach (self::DIRS as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->getExtension() !== 'php') continue;
                $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($f->getPathname(), strlen($root) + 1));
                if (str_starts_with($rel, 'app/Support/Company')) continue;
                foreach (self::scanSource((string) file_get_contents($f->getPathname()), $ctx) as $site) $out[] = $rel . '::' . $site;
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    /** @return array{tables: string, models: string, scoped: ?string, settings: string} */
    public static function context(string $root): array
    {
        $scoped = self::scopedModels($root);

        return [
            'tables' => self::tablePattern(),
            'models' => self::modelPattern($root),
            'scoped' => $scoped === [] ? null : '/\b(?:' . implode('|', $scoped) . ')::/',
            'settings' => '/[\'"](?:' . implode('|', array_map(fn ($k) => preg_quote($k, '/'), CompanySetting::KEYS)) . ')[\'"]/',
        ];
    }

    /** @return list<string> "method@table" of one file's source */
    public static function scanSource(string $src, array $ctx): array
    {
        $methods = self::methods($src);
        // Methods of this file that carry a row scope: calling one ($this->scopeAds(…)) is a row scope too.
        $wrappers = [];
        foreach ($methods as $name => $bodies) {
            foreach ($bodies as $tokens) {
                if (preg_match(self::rowScope([]), self::text($tokens))) $wrappers[] = $name;
            }
        }
        $wrappers = array_values(array_unique($wrappers));
        $scopeRe = self::rowScope($wrappers);
        $out = [];
        foreach ($methods as $name => $bodies) {
            foreach ($bodies as $tokens) {
                $dropsScope = (bool) preg_match('/withoutGlobalScopes?\b/', self::text($tokens));
                foreach (self::flagged(self::statements($tokens), $ctx, $scopeRe, $dropsScope) as $table) $out[] = $name . '@' . $table;
            }
        }

        return array_values(array_unique($out));
    }

    /** The row-scope regex, with the same-file wrapper methods. */
    private static function rowScope(array $wrappers): string
    {
        $alts = [
            '\bCompany::(?:' . self::COMPANY_ROW . ')\s*\(',
            '\b(?:' . self::HELPERS . ')::',
            // Spec 381: the user-company helpers' row scopes (users' company, or the company of a row's user).
            '\\b(?:UserCompanies::(?:scope|forViewer|idsOf|foreignIds|ownIds|ownIdsOrRefuse)|ViewerRows::(?:scope|scopeCompany))\\s*\\(',
            // Company::host() / current() as the value of a host_scope predicate on the same statement.
            'host_scope[\'"]\s*,\s*(?:[\'"]=[\'"]\s*,\s*)?\\\\?(?:App\\\\Support\\\\)?Company::(?:host|current)\s*\(',
        ];
        if ($wrappers !== []) $alts[] = '(?:\$this->|self::|static::)(?:' . implode('|', array_map(fn ($w) => preg_quote($w, '/'), $wrappers)) . ')\s*\(';

        return '/' . implode('|', $alts) . '/';
    }

    /**
     * @param list<string> $stmts
     * @return list<string> the tables (or model names, or "setting") read without a row scope
     */
    private static function flagged(array $stmts, array $ctx, string $scopeRe, bool $dropsScope): array
    {
        $scopedVars = [];
        $pending = []; // statement index => [assigned var, tables]
        foreach ($stmts as $i => $s) {
            $code = $dropsScope || $ctx['scoped'] === null ? $s : (string) preg_replace($ctx['scoped'], '', $s);
            // Spec 381: a schema check (Schema::hasTable / hasColumn / getColumnListing …) reads no rows: its table name is not a read.
            $code = (string) preg_replace('/\bSchema::\w+\s*\((?:[^()]|\([^()]*\))*\)/', '', $code);
            $assigned = preg_match('/^\s*(\$\w+)\s*=(?!=)/', $code, $m) ? $m[1] : null;
            $tables = [];
            if (preg_match_all($ctx['tables'], $code, $mm)) foreach ($mm[1] as $t) $tables[] = strtolower($t);
            if (preg_match_all($ctx['models'], $code, $mm)) foreach ($mm[0] as $t) $tables[] = rtrim($t, ':');
            $setting = (bool) preg_match($ctx['settings'], $code);
            $scoped = (bool) preg_match($scopeRe, $code);
            if (!$scoped) {
                foreach ($scopedVars as $v => $_) {
                    if ($v !== $assigned && preg_match('/' . preg_quote($v, '/') . '\b/', $code)) { $scoped = true; break; }
                }
            }
            // A later statement hands an earlier unscoped variable to a row scope: that earlier statement is scoped.
            if (preg_match($scopeRe, $code)) {
                foreach ($pending as $j => [$v, $_t]) {
                    if ($v !== null && $v !== $assigned && preg_match('/' . preg_quote($v, '/') . '\b/', $code)) { unset($pending[$j]); $scopedVars[$v] = true; }
                }
            }
            if ($setting && !$scoped && !preg_match('/\b(?:CompanySetting|CompanyConfig)::/', $code)) $tables[] = 'setting';
            if ($tables === []) continue;
            if ($scoped) {
                if ($assigned !== null) $scopedVars[$assigned] = true;
                continue;
            }
            $tables = array_values(array_unique($tables));
            if ($assigned !== null) $pending[$i] = [$assigned, $tables];
            else foreach ($tables as $t) $pending[$i . ':' . $t] = [null, [$t]];
        }
        $out = [];
        foreach ($pending as [, $tables]) foreach ($tables as $t) $out[] = $t;

        return array_values(array_unique($out));
    }

    /**
     * The statements of a method body (tokens without comments). A `;` or a block brace outside parentheses ends a
     * statement. A closure body inside parentheses stays in its statement, unless it holds two or more statements: then
     * its statements are listed on their own and the body is left out of the outer one.
     *
     * @return list<string>
     */
    private static function statements(array $tokens): array
    {
        $out = [];
        $cur = '';
        $paren = 0;
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            $s = is_array($t) ? $t[1] : $t;
            if (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES)) {
                // "{$x}" inside a string: copy up to its closing brace.
                $depth = 1;
                $cur .= $s;
                for ($i++; $i < $n && $depth > 0; $i++) {
                    $u = $tokens[$i];
                    $us = is_array($u) ? $u[1] : $u;
                    if ($us === '{' || (is_array($u) && ($u[0] === T_CURLY_OPEN || $u[0] === T_DOLLAR_OPEN_CURLY_BRACES))) $depth++;
                    if ($us === '}') $depth--;
                    $cur .= $us;
                }
                $i--;
                continue;
            }
            if ($s === '(' || $s === '[') { $paren++; $cur .= $s; continue; }
            if ($s === ')' || $s === ']') { $paren = max(0, $paren - 1); $cur .= $s; continue; }
            if ($s === '{' && $paren > 0) {
                // A closure (or match) body inside a call: find its end.
                $depth = 1;
                $body = [];
                for ($i++; $i < $n; $i++) {
                    $u = $tokens[$i];
                    $us = is_array($u) ? $u[1] : $u;
                    if ($us === '{' || (is_array($u) && ($u[0] === T_CURLY_OPEN || $u[0] === T_DOLLAR_OPEN_CURLY_BRACES))) $depth++;
                    if ($us === '}' && --$depth === 0) break;
                    $body[] = $u;
                }
                $inner = self::statements($body);
                if (count($inner) >= 2) {
                    foreach ($inner as $x) $out[] = $x;
                    $cur .= '{…}';
                } else {
                    $cur .= '{' . self::text($body) . '}';
                }
                continue;
            }
            if ($paren === 0 && ($s === ';' || $s === '{' || $s === '}')) {
                if (trim($cur) !== '') $out[] = trim($cur);
                $cur = '';
                continue;
            }
            $cur .= $s;
        }
        if (trim($cur) !== '') $out[] = trim($cur);

        return $out;
    }

    private static function text(array $tokens): string
    {
        $s = '';
        foreach ($tokens as $t) $s .= is_array($t) ? $t[1] : $t;

        return $s;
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

    /** @return array<string, list<array>> method name => the token lists of its bodies (comments removed, braces excluded) */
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
            $body = [];
            for (; $j < $n; $j++) {
                $t = $tokens[$j];
                if (is_array($t)) {
                    if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue;
                    if ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) $depth++;
                    if ($depth > 0) $body[] = $t;
                    continue;
                }
                if ($t === '{' && $depth++ === 0) continue;
                if ($t === '}' && --$depth === 0) break;
                $body[] = $t;
            }
            $out[$name][] = $body;
            $i = $j;
        }

        return $out;
    }
}
