<?php

namespace App\Support\CompanyMove;

use App\Support\Company;
use App\Support\CompanySetting;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Spec 372 (plan section 4): the rules that are not a plain copy: app_settings, the user and role pivots, the company
 * rows of moved users and pages.
 */
class Specials
{
    /** Tables written only by this class (no id batches). */
    public const OWN = ['app_settings', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'];

    /** List settings whose user ids are joined (plan 3.2 rows 4 and 5). */
    public const UNION_KEYS = ['ai_checker_allowed_user_ids'];

    public function __construct(private Context $ctx, private Copier $copier)
    {
    }

    /** @return array{inserted: int, skipped: int, seconds: float} */
    public function run(string $table, bool $live = false): array
    {
        $t0 = microtime(true);
        $n = match ($table) {
            // live (history, resync): the target is in use, so only keys it does not have yet are added
            'app_settings' => $this->appSettings($live),
            'model_has_roles', 'model_has_permissions', 'role_has_permissions' => $this->pivots($table),
        };

        return ['inserted' => $n, 'skipped' => 0, 'kept' => 0, 'seconds' => round(microtime(true) - $t0, 3)];
    }

    /** After a table's rows are copied. */
    public function after(string $table): void
    {
        match ($table) {
            'users' => $this->userCompanies(),
            'page_settings' => $this->pageCompanies(),
            default => null,
        };
    }

    // ---- app_settings ------------------------------------------------------------------------------------------------

    /**
     * What the move does with each source setting (plan 4.2), and what stops it.
     *
     * @return array{writes: array<int, array{0: string, 1: ?string, 2: string}>, blockers: array<int, string>, notes: array<int, string>}
     */
    public function settingsPlan(bool $countHeld = false): array
    {
        $co = $this->ctx->co;
        $o = $this->ctx->offset;
        $marks = Settings::classified();
        $target = $this->ctx->target()->table('app_settings')->pluck('value', 'key')->all();
        // Q2 (2026-12-13): the moved company reads only its own per-company rows, never the target's plain value
        $writes = [['company.' . $co . '.active', '0', 'absent'], [CompanySetting::ownOnlyKey($co), '1', 'absent']];
        $blockers = $notes = [];
        foreach ($marks as $k => $m) {
            if ($m === 'company' && !CompanySetting::scoped(rtrim($k, '*'))) $blockers[] = "settings file: $k is marked company but is not per company in the code (CompanySetting::KEYS)";
        }

        $seen = [];
        foreach ($this->ctx->source()->table('app_settings')->orderBy('id')->get(['key', 'value']) as $r) {
            $key = (string) $r->key;
            $seen[$key] = true;
            $value = $r->value === null ? null : (string) $r->value;
            if (str_starts_with($key, Context::PROGRESS_PREFIX) || str_starts_with($key, Company::USER_PREFIX)) continue;
            // --hold-encrypted (rehearsal, no source key): an encrypted value is neither compared nor written, only counted
            if ($this->ctx->holds($value)) {
                if ($countHeld) $this->ctx->hold('app_settings.value');
                continue;
            }
            // a company's on/off row is this server's decision (spec 368c): setup writes 0 when it is missing, never 1
            if (preg_match('/^company\.[a-z0-9_-]+\.active$/', $key)) continue;

            if (preg_match('/^company\.([a-z0-9_-]+)\.(.+)$/', $key, $m)) {
                $have = $target[$key] ?? null;
                if ($m[1] === $co && !in_array($m[2], Company::FIELDS, true)) {
                    if ($have === null) $writes[] = [$key, $value, 'own'];
                    elseif (!$this->samePlain($value, $have)) $blockers[] = "app_settings $key differs on the target";
                } elseif ($m[1] !== $co) {
                    // another company's key is never written by this move (spec 372 review 8)
                    $notes[] = "app_settings $key is " . $m[1] . "'s, not $co's: not written";
                } elseif ($have === null) {
                    $writes[] = [$key, $value, 'absent'];
                } elseif (!$this->samePlain($value, $have)) {
                    $notes[] = "app_settings $key differs (the target's value stays)";
                }
                continue;
            }
            if (preg_match('/^(supply\.access\.user\.|meta_ads\.connection\.)(\d+)(.*)$/s', $key, $m)) {
                $writes[] = [$m[1] . ((int) $m[2] + $o) . $m[3], $value, 'own'];
                continue;
            }
            // spec 378: the site read actor list is per company (company.<co>.<its key>; another company never reads
            // the server's plain row). The moved company's list goes there unchanged: its pairs are gateway account ids,
            // not this site's user ids. No source row: nothing is written, and its reads stay off (spec 357).
            if ($key === \App\Services\SiteRead\SiteReadActors::KEY) {
                $own = 'company.' . $co . '.' . $key;
                if (!array_key_exists($own, $target)) $writes[] = [$own, $value, 'own'];
                elseif ((string) $value !== (string) $target[$own]) $blockers[] = "app_settings $own differs on the target";
                continue;
            }
            if (in_array($key, self::UNION_KEYS, true)) {
                $writes[] = [$key, $this->union($key, $target[$key] ?? null, $value), 'union'];
                continue;
            }
            if (CompanySetting::scoped($key)) {
                $writes[] = [CompanySetting::companyKey($key, $co), $value, 'own'];
                continue;
            }
            $mark = Settings::mark($key, $marks);
            if ($mark === 'target') continue; // this database's value only: the moved company's is never copied
            if (!array_key_exists($key, $target)) {
                // a plain key only the source has would become the target company's too (spec 372 review 8): the owner
                // marks it company (per company in the code) or target (not copied) first
                $blockers[] = "app_settings $key is only in the source: mark it company or target in database/company_move/settings.php";
                continue;
            }
            if ($this->samePlain($value, $target[$key])) continue;
            $blockers[] = $mark === 'company'
                ? "app_settings $key is marked company but is not per company in the code"
                : "app_settings $key differs and is not marked in database/company_move/settings.php";
        }

        // A per-company key the source never saved: with the own-only row (CompanySetting::ownOnlyKey) the moved company reads
        // its code default, as on its own server, not the target's plain value. Listed so the rehearsal shows them.
        foreach (CompanySetting::KEYS as $k) {
            if (str_starts_with($k, 'ai_followups.')) continue; // AiFollowups reads only the company's own rows
            if (!isset($seen[$k]) && array_key_exists($k, $target) && !array_key_exists(CompanySetting::companyKey($k, $co), $target)) {
                $notes[] = "app_settings $k is not on the source: $co reads its code default, not the target's value";
            }
        }

        return ['writes' => $writes, 'blockers' => $blockers, 'notes' => $notes];
    }

    private function appSettings(bool $live = false): int
    {
        $plan = $this->settingsPlan(true);
        if ($live) $plan['writes'] = array_values(array_filter($plan['writes'], fn ($w) => $w[2] !== 'union'));
        if ($plan['blockers'] !== []) throw new RuntimeException("Refused (app_settings):\n- " . implode("\n- ", $plan['blockers']));
        $w = $this->copier->writer();
        $n = 0;
        foreach ($plan['writes'] as [$key, $value, $mode]) {
            $now = $this->ctx->target()->table('app_settings')->where('key', $key)->value('value');
            if ($now !== null && ($live || $mode === 'absent' || $this->samePlain($value, $now, $mode !== 'union'))) continue;
            $w->setting($key, $mode === 'union' ? $value : $this->ctx->reencrypt($value, 'app_settings.value'), $mode);
            $n++;
        }

        return $n;
    }

    /** The list setting with the moved company's user ids (+ offset) added. */
    private function union(string $key, ?string $target, ?string $source): string
    {
        $o = $this->ctx->offset;
        if ($key === 'ai_checker_allowed_user_ids') {
            $t = json_decode((string) $target, true) ?: [];
            $s = array_map(fn ($id) => (int) $id + $o, json_decode((string) $source, true) ?: []);

            return json_encode(array_values(array_unique(array_merge(array_map('intval', $t), $s))));
        }
        $parts = array_values(array_filter(array_map('trim', explode(',', (string) $target))));
        foreach (array_filter(array_map('trim', explode(',', (string) $source))) as $p) {
            $p = preg_replace_callback('/:(\d+)$/', fn ($m) => ':' . ((int) $m[1] + $o), $p);
            if (!in_array($p, $parts, true)) $parts[] = $p;
        }

        return implode(',', $parts);
    }

    /** Same value, encrypted ones compared as plain text ($sourceSide: $a is encrypted with the source key). */
    /**
     * The app_settings keys the move would still write (the target does not hold the value setup writes), and the
     * plan's blockers: --verify --freeze-set. Reads only.
     *
     * @return array{pending: array<int, string>, blockers: array<int, string>}
     */
    public function settingsPending(): array
    {
        $plan = $this->settingsPlan();
        $pending = [];
        foreach ($plan['writes'] as [$key, $value, $mode]) {
            $now = $this->ctx->target()->table('app_settings')->where('key', $key)->value('value');
            if ($now !== null && ($mode === 'absent' || $this->samePlain($value, $now, $mode !== 'union'))) continue;
            $pending[] = $key;
        }

        return ['pending' => $pending, 'blockers' => $plan['blockers']];
    }

    private function samePlain(?string $a, ?string $b, bool $sourceSide = true): bool
    {
        return (string) $this->ctx->plain($a, $sourceSide) === (string) $this->ctx->plain($b, false);
    }

    // ---- pivots ------------------------------------------------------------------------------------------------------

    private function pivots(string $table): int
    {
        $w = $this->copier->writer();
        $n = 0;
        foreach ($this->ctx->source()->table($table)->get() as $r) {
            $r = (array) $r;
            if ($table === 'role_has_permissions') {
                if (!Maps::copied('roles', $this->ctx, (int) $r['role_id'])) continue; // a shared role keeps the target's permissions
                $row = ['permission_id' => $this->ctx->id('permissions', $r['permission_id']), 'role_id' => $this->ctx->id('roles', $r['role_id'])];
            } else {
                if (($r['model_type'] ?? '') !== \App\Models\User::class) throw new RuntimeException("Refused: $table has a row for " . $r['model_type'] . ', not a user.');
                $ref = $table === 'model_has_roles' ? 'role_id' : 'permission_id';
                $row = [$ref => $this->ctx->id($table === 'model_has_roles' ? 'roles' : 'permissions', $r[$ref]), 'model_type' => $r['model_type'],
                    'model_id' => $this->ctx->id('users', $r['model_id'])];
            }
            $before = $this->ctx->target()->table($table)->where($row)->exists();
            $w->pivot($table, $row);
            $n += $before ? 0 : 1;
        }

        return $n;
    }

    // ---- company rows ------------------------------------------------------------------------------------------------

    private function userCompanies(): void
    {
        $w = $this->copier->writer();
        $have = $this->ctx->target()->table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->pluck('value', 'key');
        foreach ($this->ctx->source()->table('users')->orderBy('id')->pluck('id') as $id) {
            $key = Company::USER_PREFIX . ((int) $id + $this->ctx->offset);
            if (($have[$key] ?? null) !== $this->ctx->co && $this->ctx->target()->table('users')->where('id', (int) $id + $this->ctx->offset)->exists()) {
                $w->setting($key, $this->ctx->co);
            }
        }
        Company::flush();
    }

    private function pageCompanies(): void
    {
        $w = $this->copier->writer();
        $assigned = AssignedPages::of($this->ctx->co);
        foreach (self::pageNames($this->ctx->source(), $this->ctx) as $page) {
            if (isset($assigned[Company::pageKey($page)])) continue; // below
            // owner's ruling (2026-12-13): a shared channel name gets no page company row; each order keeps its company row
            if (!SharedChannels::has($this->ctx, $page)) $w->pageCompany($page);
        }
        // owner's ruling (2026-12-13): a name assigned to the moving company (database/company_move/pages.php). First the
        // target's own orders under it get a row naming the target's company (they stay the target's), then the name's
        // company row becomes the moving company's, also over the row company:tag-own wrote for the target.
        foreach ($assigned as $page) {
            $this->ctx->target()->transaction(function () use ($w, $page) {
                AssignedPages::pin($this->ctx, $page);
                $w->pageCompany($page, true);
            });
        }
        Company::flush();
    }

    /**
     * Every page name in the page columns of a database (plan 4.3), case kept as first seen, the reserved `_all` pages
     * left out. $ownOnly (the target): without the moved rows.
     * Host tables are left out (368c-368e): their rows carry the company in host_scope, so a name there (a channel such as
     * TELE in the J&T mappings, an ad's page) is not claimed for the company; two companies may both use it.
     *
     * @return array<int, string>
     */
    public static function pageNames(Connection $db, Context $ctx, bool $ownOnly = false): array
    {
        return array_values(array_map(fn ($e) => $e['name'], self::pageNameTables($db, $ctx, $ownOnly)));
    }

    /**
     * The same names with where each is found: page key => ['name' => as first seen, 'tables' => [table.column, ...]].
     *
     * @return array<string, array{name: string, tables: array<int, string>}>
     */
    public static function pageNameTables(Connection $db, Context $ctx, bool $ownOnly = false): array
    {
        $out = [];
        foreach (Catalog::tables() as $table => [$strategy, $size, , $o]) {
            if (in_array($strategy, ['skip', 'host'], true) || empty($o['pages'])) continue;
            $pk = Catalog::pk($table) ?? 'id';
            foreach ($o['pages'] as $col) {
                foreach (self::distinct($db, $table, $col, $pk, $ownOnly ? $ctx : null) as $v) {
                    $v = trim((string) $v);
                    if ($v === '' || str_starts_with($v, Company::ALL_PAGE)) continue;
                    $k = mb_strtolower($v);
                    $out[$k] ??= ['name' => $v, 'tables' => []];
                    if (!in_array("$table.$col", $out[$k]['tables'], true)) $out[$k]['tables'][] = "$table.$col";
                }
            }
        }
        ksort($out);

        return $out;
    }

    /** Page ids used in the source's chat tables that have no botcake/page_id row (active or not) in the source. */
    public static function unmappedPageIds(Context $ctx): array
    {
        return array_keys(self::unmappedPageIdUses($ctx));
    }

    /**
     * The same page ids, each with the table.column values it is found in (so --plan can say where). The stress-test page
     * ids (isStressPageId) are not in it: their rows are left out (pageIdScan()['stress']).
     *
     * @return array<string, array<int, string>>
     */
    public static function unmappedPageIdUses(Context $ctx): array
    {
        return self::pageIdScan($ctx)['unmapped'];
    }

    /**
     * One pass over the source's page id columns (grouped counts in id windows): the unmapped page ids (as above), and
     * per table.column the rows of the stress-test page ids, which the move leaves out (owner's ruling 2026-12-13).
     *
     * @return array{unmapped: array<string, array<int, string>>, stress: array<string, int>}
     */
    public static function pageIdScan(Context $ctx, ?array $tables = null): array
    {
        $src = $ctx->source();
        $known = $src->table('page_settings')->where('provider', 'botcake')->where('key', 'page_id')->pluck('value')
            ->map(fn ($v) => trim((string) $v))->flip();
        $out = $stress = [];
        foreach (Catalog::tables() as $table => [$strategy, , , $o]) {
            if ($strategy === 'skip' || empty($o['page_ids'])) continue;
            if ($tables !== null && !in_array($table, $tables, true)) continue;
            foreach ($o['page_ids'] as $col) {
                foreach (self::distinct($src, $table, $col, Catalog::pk($table) ?? 'id', null, true) as $v => $n) {
                    $v = trim((string) $v);
                    if (self::isStressPageId($v)) {
                        $stress["$table.$col"] = ($stress["$table.$col"] ?? 0) + $n;
                        continue;
                    }
                    if ($v !== '' && $v !== '0' && !$known->has($v)) $out[$v][] = "$table.$col";
                }
            }
        }
        ksort($out);

        return ['unmapped' => $out, 'stress' => $stress];
    }

    /** A page id of the botcake:stress-page test pages (config company_move.stress_page_ids, inclusive). */
    public static function isStressPageId(mixed $v): bool
    {
        $v = trim((string) $v);
        if ($v === '' || !ctype_digit($v)) return false;
        [$a, $b] = config('company_move.stress_page_ids', [990000000000001, 990000000000099]);

        return (int) $v >= (int) $a && (int) $v <= (int) $b;
    }

    /** The id window distinct() starts with. */
    public const DISTINCT_WINDOW = 1000000;

    /**
     * Distinct values of a column, read in id windows (Windows: 1,000,000 ids, smaller after a 3024 on a cold disk).
     * $counts: value => rows instead (one GROUP BY per window).
     */
    private static function distinct(Connection $db, string $table, string $col, string $pk, ?Context $ownOf, bool $counts = false): array
    {
        $max = (int) $db->table($table)->max($pk);
        $min = (int) $db->table($table)->min($pk);
        $own = $ownOf?->range($table);
        $out = [];
        Windows::walk($table, $col, $min, $max, self::DISTINCT_WINDOW, function (int $lo, int $hi) use ($db, $table, $col, $pk, $own, $counts) {
            $q = $db->table($table)->whereBetween($pk, [$lo, $hi]);
            if ($own !== null) {
                [$a, $b] = $own;
                $q->where(fn ($w) => $w->where($pk, '<', $a)->orWhere($pk, '>', $b));
            }
            if ($counts) return $q->groupBy($col)->selectRaw($db->getQueryGrammar()->wrap($col) . ' as v, count(*) as n')->get()->map(fn ($r) => [$r->v, (int) $r->n])->all();

            return $q->distinct()->pluck($col)->map(fn ($v) => [$v, 1])->all();
        }, function ($pairs) use (&$out) {
            foreach ($pairs as [$v, $n]) $out[(string) $v] = ($out[(string) $v] ?? 0) + $n;
        });

        return $counts ? $out : array_keys($out);
    }
}
