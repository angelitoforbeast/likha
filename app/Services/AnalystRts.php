<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mira RTS = ang RTS% na tinype ng analyst (may dahilan); hindi ito ang formula (RtsProjection) at hindi ang Set RTS
 * ng staff (rts_pct). Nasa page_settings: provider "analyst", key "rts_pct:<canonical item>" at "rts_reason:<canonical item>".
 * Ang history (sino/kailan, dating value) ay ang mga pinalitang row ng page_settings.
 */
class AnalystRts
{
    public const PROVIDER = 'analyst';
    public const PCT = 'rts_pct:';
    public const REASON = 'rts_reason:';
    private const TZ = 'Asia/Manila';

    /**
     * Ang key ng analyst na tinatanggap ng PageSettings (may item name sa dulo, kaya hindi pasok sa karaniwang key rule):
     * ang value, ang dahilan, at ang day row ng araw-araw na tantya (AnalystRtsDaily).
     */
    public static function isKey(string $provider, string $key): bool
    {
        return $provider === self::PROVIDER && strlen($key) > strlen(self::PCT)
            && (str_starts_with($key, self::PCT) || str_starts_with($key, self::REASON) || str_starts_with($key, AnalystRtsDaily::DAY));
    }

    /**
     * Spec 380: the analyst rows (page_settings, provider "analyst") of $co (default: the current company; PageRows:
     * host_scope, NULL = the server's default company) whose key starts with one of $prefixes. LIKE's `_` and `%` are
     * escaped, so the (provider, key, active) index range stops at the prefix: an unescaped "rts_pct:%" ranges over
     * "rts" (every rts_day: row) and reads the whole table.
     */
    public static function rows(array $prefixes, ?string $co = null): \Illuminate\Database\Query\Builder
    {
        $q = \App\Support\PageRows::table('page_settings', $co)->where('provider', self::PROVIDER);
        $col = $q->getGrammar()->wrap('key');
        $like = $q->getConnection()->getDriverName() === 'sqlite' ? "$col LIKE ? ESCAPE '\\'" : "$col LIKE ?";

        return $q->where(function ($w) use ($prefixes, $like) {
            foreach ($prefixes as $p) $w->orWhereRaw($like, [addcslashes($p, '\\_%') . '%']);
        });
    }

    /** Ang value na isinusulat: hanggang 2 decimal, walang trailing zero (hal. "33", "32.5"). */
    public static function format(float $pct): string
    {
        return rtrim(rtrim(number_format(round($pct, 2), 2, '.', ''), '0'), '.');
    }

    /** Pinakahuling value bawat page+item: itemKey => [pct, reason, at, prev, source (auto = ang araw-araw na run)]. */
    public function all(): array
    {
        if (!Schema::hasTable('page_settings')) return [];

        $out = [];
        $reasons = [];
        $cols = ['page_name', 'key', 'value', 'created_at'];
        if (Schema::hasColumn('page_settings', 'source')) $cols[] = 'source';
        $rows = self::rows([self::PCT, self::REASON])->where('active', true)->orderBy('id')->get($cols);
        foreach ($rows as $r) {
            $pk = strtolower(trim((string) $r->page_name));
            if (str_starts_with($r->key, self::PCT)) {
                $out[$pk . '||' . substr($r->key, strlen(self::PCT))] = [
                    'pct' => (float) $r->value, 'reason' => null, 'at' => $r->created_at ? (string) $r->created_at : null, 'prev' => null,
                    'source' => $r->source ?? null,
                ];
            } elseif (str_starts_with($r->key, self::REASON)) {
                $reasons[$pk . '||' . substr($r->key, strlen(self::REASON))] = (string) $r->value;
            }
        }
        foreach ($out as $k => &$o) $o['reason'] = $reasons[$k] ?? null;
        unset($o);
        if ($out === []) return $out;

        // Dating value = pinakabagong pinalitang row ng parehong key.
        $old = self::rows([self::PCT])->where('active', false)
            ->orderBy('id')->get(['page_name', 'key', 'value']);
        foreach ($old as $r) {
            $k = strtolower(trim((string) $r->page_name)) . '||' . substr($r->key, strlen(self::PCT));
            if (isset($out[$k])) $out[$k]['prev'] = (float) $r->value;
        }

        return $out;
    }

    /** Isang page+item. Ibinabalik ang error text kapag walang tugmang setting row o hindi pumasa, kung hindi null. */
    public function save(string $page, string $item, float $pct, string $reason): ?string
    {
        if (!Schema::hasTable('page_settings')) return 'Wala pang page_settings table.';
        $aliases = new ItemAliasResolver();
        $want = RtsProjection::itemKey($page, $item, $aliases);
        $today = Carbon::now(self::TZ)->toDateString();

        // Spec 368b, 368l (i): another company's setting row is not one here (same answer as an unknown page).
        $rows = \App\Models\PageItemSetting::table()
            ->whereRaw('LOWER(TRIM(page_name)) = ?', [strtolower(trim($page))])
            ->where('effective_date', '<=', $today)
            ->orderByDesc('effective_date')->orderByDesc('id')
            ->get(['page_name', 'item_name']);
        $target = $rows->first(fn ($r) => RtsProjection::itemKey((string) $r->page_name, (string) $r->item_name, $aliases) === $want);
        if (!$target) return 'Walang page+item na ganito sa settings.';

        $canon = $aliases->canonicalKey($item);
        $value = self::format($pct);
        $settings = new PageSettings();
        try {
            // source "mira": tinype ng analyst (ang araw-araw na run ay "auto").
            DB::transaction(function () use ($settings, $target, $canon, $value, $reason) {
                $settings->set((string) $target->page_name, self::PROVIDER, self::PCT . $canon, $value, system: true, source: 'mira');
                $settings->set((string) $target->page_name, self::PROVIDER, self::REASON . $canon, $reason, system: true, source: 'mira');
            });
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }
}
