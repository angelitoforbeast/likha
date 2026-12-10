<?php

namespace App\Support\CompanyMove;

use App\Services\OrderEncode\NotesBuilder;
use App\Support\Company;
use App\Support\CompanySetting;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Spec 372 (plan section 4): the rules that are not a plain copy: app_settings, the user and role pivots, the company
 * rows of moved users and pages, and the evidence of shared address notes.
 */
class Specials
{
    /** Tables written only by this class (no id batches). */
    public const OWN = ['app_settings', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'];

    /** List settings whose user ids are joined (plan 3.2 rows 4 and 5). */
    public const UNION_KEYS = ['ai_checker_allowed_user_ids', \App\Services\SiteRead\SiteReadActors::KEY];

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
            'address_notes' => $this->mergeNotes(),
            default => null,
        };
    }

    // ---- app_settings ------------------------------------------------------------------------------------------------

    /**
     * What the move does with each source setting (plan 4.2), and what stops it.
     *
     * @return array{writes: array<int, array{0: string, 1: ?string, 2: string}>, blockers: array<int, string>, notes: array<int, string>}
     */
    public function settingsPlan(): array
    {
        $co = $this->ctx->co;
        $o = $this->ctx->offset;
        $marks = Settings::classified();
        $target = $this->ctx->target()->table('app_settings')->pluck('value', 'key')->all();
        $writes = [['company.' . $co . '.active', '0', 'absent']];
        $blockers = $notes = [];
        foreach ($marks as $k => $m) {
            if ($m === 'company' && !CompanySetting::scoped(rtrim($k, '*'))) $blockers[] = "settings file: $k is marked company but is not per company in the code (CompanySetting::KEYS)";
        }

        foreach ($this->ctx->source()->table('app_settings')->orderBy('id')->get(['key', 'value']) as $r) {
            $key = (string) $r->key;
            $value = $r->value === null ? null : (string) $r->value;
            if (str_starts_with($key, Context::PROGRESS_PREFIX) || str_starts_with($key, Company::USER_PREFIX)) continue;
            // a company's on/off row is this server's decision (spec 368c): setup writes 0 when it is missing, never 1
            if (preg_match('/^company\.[a-z0-9_-]+\.active$/', $key)) continue;

            if (preg_match('/^company\.([a-z0-9_-]+)\.(.+)$/', $key, $m)) {
                $have = $target[$key] ?? null;
                if ($m[1] === $co && !in_array($m[2], Company::FIELDS, true)) {
                    if ($have === null) $writes[] = [$key, $value, 'own'];
                    elseif (!$this->samePlain($value, $have)) $blockers[] = "app_settings $key differs on the target";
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
            if (in_array($key, self::UNION_KEYS, true)) {
                // the read API is turned on by hand only (spec 357): with no row here the move adds none
                if ($key === \App\Services\SiteRead\SiteReadActors::KEY && !array_key_exists($key, $target)) {
                    $notes[] = "app_settings $key is not on this server: the moved users' read access is not added (turn it on by hand)";
                    continue;
                }
                $writes[] = [$key, $this->union($key, $target[$key] ?? null, $value), 'union'];
                continue;
            }
            if (CompanySetting::scoped($key)) {
                $writes[] = [CompanySetting::companyKey($key, $co), $value, 'own'];
                continue;
            }
            if (!array_key_exists($key, $target)) {
                $writes[] = [$key, $value, 'absent'];
                $notes[] = "app_settings $key is only in the source: copied as a shared key";
                continue;
            }
            if ($this->samePlain($value, $target[$key])) continue;
            $mark = Settings::mark($key, $marks);
            if ($mark === 'target') continue;
            $blockers[] = $mark === 'company'
                ? "app_settings $key is marked company but is not per company in the code"
                : "app_settings $key differs and is not marked in database/company_move/settings.php";
        }

        return ['writes' => $writes, 'blockers' => $blockers, 'notes' => $notes];
    }

    private function appSettings(bool $live = false): int
    {
        $plan = $this->settingsPlan();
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
        foreach (self::pageNames($this->ctx->source(), $this->ctx) as $page) $w->pageCompany($page);
        Company::flush();
    }

    /**
     * Every page name in the page columns of a database (plan 4.3), case kept as first seen, the reserved `_all` pages
     * left out. $ownOnly (the target): without the moved rows.
     *
     * @return array<int, string>
     */
    public static function pageNames(Connection $db, Context $ctx, bool $ownOnly = false): array
    {
        $out = [];
        foreach (Catalog::tables() as $table => [$strategy, $size, , $o]) {
            if ($strategy === 'skip' || empty($o['pages'])) continue;
            $pk = Catalog::pk($table) ?? 'id';
            foreach ($o['pages'] as $col) {
                foreach (self::distinct($db, $table, $col, $pk, $ownOnly ? $ctx : null) as $v) {
                    $v = trim((string) $v);
                    if ($v === '' || str_starts_with($v, Company::ALL_PAGE)) continue;
                    $out[mb_strtolower($v)] ??= $v;
                }
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** Page ids used in the source's chat tables that have no botcake/page_id row (active or not) in the source. */
    public static function unmappedPageIds(Context $ctx): array
    {
        $src = $ctx->source();
        $known = $src->table('page_settings')->where('provider', 'botcake')->where('key', 'page_id')->pluck('value')
            ->map(fn ($v) => trim((string) $v))->flip();
        $out = [];
        foreach (Catalog::tables() as $table => [$strategy, , , $o]) {
            if ($strategy === 'skip' || empty($o['page_ids'])) continue;
            foreach ($o['page_ids'] as $col) {
                foreach (self::distinct($src, $table, $col, Catalog::pk($table) ?? 'id', null) as $v) {
                    $v = trim((string) $v);
                    if ($v !== '' && $v !== '0' && !$known->has($v)) $out[$v] = true;
                }
            }
        }
        ksort($out);

        return array_keys($out);
    }

    /** Distinct values of a column, read in id ranges of 1,000,000 (bounded reads on a big table). */
    private static function distinct(Connection $db, string $table, string $col, string $pk, ?Context $ownOf): array
    {
        $max = (int) $db->table($table)->max($pk);
        $min = (int) $db->table($table)->min($pk);
        $out = [];
        for ($lo = $min; $lo <= $max; $lo += 1000000) {
            $q = $db->table($table)->whereBetween($pk, [$lo, $lo + 999999]);
            if ($ownOf !== null) {
                [$a, $b] = $ownOf->range($table);
                $q->where(fn ($w) => $w->where($pk, '<', $a)->orWhere($pk, '>', $b));
            }
            foreach ($q->distinct()->pluck($col) as $v) $out[(string) $v] = true;
        }

        return array_keys($out);
    }

    // ---- address notes -----------------------------------------------------------------------------------------------

    /**
     * Shared written keys (plan 4.4): the target's note stays and receives the source note's orders through the
     * builder's own merge; a reviewed source answer fills a target note that is not reviewed.
     */
    private function mergeNotes(): void
    {
        $builder = app(NotesBuilder::class);
        $this->ctx->source()->table('address_notes')->orderBy('id')->chunk(500, function ($rows) use ($builder) {
            $keys = $rows->pluck('written_key')->all();
            $own = $this->ctx->own('address_notes')->whereIn('written_key', $keys)->get()->keyBy(fn ($r) => mb_strtolower((string) $r->written_key));
            foreach ($rows as $s) {
                $t = $own->get(mb_strtolower((string) $s->written_key));
                if ($t === null) continue;
                $answers = [NotesBuilder::answerHash([(string) $s->province, (string) $s->city, (string) $s->barangay]) => [(string) $s->province, (string) $s->city, (string) $s->barangay]];
                foreach ((array) json_decode((string) $s->conflicts, true) as $c) {
                    $a = [(string) ($c['province'] ?? ''), (string) ($c['city'] ?? ''), (string) ($c['barangay'] ?? '')];
                    $answers[NotesBuilder::answerHash($a)] = $a;
                }
                $sources = array_values(array_filter(explode(',', (string) $s->source)));
                $obs = [];
                foreach ((array) json_decode((string) $s->ledger, true) as $orderId => $entry) {
                    [$hash, $delivered] = array_pad(explode(':', (string) $entry), 2, '0');
                    if (!isset($answers[$hash]) || !ctype_digit((string) $orderId)) continue;
                    $obs[] = ['id' => (int) $orderId + $this->ctx->offset, 'answer' => $answers[$hash], 'sources' => $sources, 'delivered' => $delivered === '1'];
                }
                if ($obs !== []) {
                    $builder->mergeObservations((string) $t->written_key, ['province' => (string) $s->written_province, 'city' => (string) $s->written_city, 'barangay' => (string) $s->written_brgy], $obs);
                }
                if ($s->reviewed_at !== null && $t->reviewed_at === null) {
                    $this->copier->writer()->addressNote((int) $t->id, ['province' => $s->province, 'city' => $s->city, 'barangay' => $s->barangay,
                        'status' => $s->status, 'reviewed_by' => $s->reviewed_by, 'reviewed_at' => $s->reviewed_at, 'review_note' => $s->review_note]);
                }
            }
        });
    }
}
