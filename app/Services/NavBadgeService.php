<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Computes notification badge counts ("needs attention" superscript numbers)
 * for nav links. Used by:
 *   - Top nav (`/owner/nav-settings` config): badge per navlink
 *   - JNT Config Hub (/jnt/config): per-card badge + total badge on hub link itself
 *
 * Each method returns int count; render as a small red superscript dot when > 0.
 * Cached briefly per request via static memo to avoid re-querying.
 *
 * Add new check methods here, then register sa `keyToCount` map.
 */
class NavBadgeService
{
    /** Per-request memoization. */
    private static ?array $cache = null;

    /**
     * Returns badge counts keyed by nav_link.key.
     * Only includes keys with count > 0 (zero = no badge rendered).
     */
    public static function counts(): array
    {
        if (self::$cache !== null) return self::$cache;
        // Spec 368h: with more than one company the order reads carry the order-id lookups per row (OrderPages), on every
        // page load, so the counts are cached per company for CACHE_SECONDS. One company: no cache, the reads as before.
        if (!\App\Support\Company::single()) {
            return self::$cache = \Illuminate\Support\Facades\Cache::remember(self::CACHE_KEY . \App\Support\Company::cacheSuffix(),
                self::CACHE_SECONDS, fn () => self::compute());
        }

        return self::$cache = self::compute();
    }

    /** Spec 368h: the cache of counts() with more than one company (one key per company, Company::cacheSuffix()). */
    public const CACHE_KEY = 'nav_badges:counts';
    public const CACHE_SECONDS = 60;

    /** The counts, read now. */
    private static function compute(): array
    {
        $map = [
            'jnt_acct_mapping'   => self::unmappedPagesForJntAccount(),
            'jnt_sender_name'    => self::unmappedPagesForSender(),
            'jnt_item_types'     => self::unmappedItems(),
            'jnt_fee_settings'   => self::missingFeeSettings(),
            'jnt_accounts'       => self::noAccountsConfigured(),
        ];

        // Total for the JNT Config hub link.
        $jntKeys = ['jnt_acct_mapping', 'jnt_sender_name', 'jnt_item_types', 'jnt_fee_settings', 'jnt_accounts'];
        $jntTotal = 0;
        foreach ($jntKeys as $k) $jntTotal += (int) ($map[$k] ?? 0);
        $map['jnt_config'] = $jntTotal;

        // Strip zeros — view renders only when value > 0.
        return array_filter($map, fn ($v) => (int) $v > 0);
    }

    /** Count of distinct `macro_output.PAGE` not in `page_jnt_mappings.page`. */
    private static function unmappedPagesForJntAccount(): int
    {
        if (!Schema::hasTable('page_jnt_mappings') || !Schema::hasTable('macro_output')) return 0;
        $orders = DB::table('macro_output')
            ->whereNotNull('PAGE')->where('PAGE', '!=', '')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('page_jnt_mappings')
                  ->whereColumn('page_jnt_mappings.page', 'macro_output.PAGE');
                \App\Support\Company::scopeHost($q, 'page_jnt_mappings.host_scope'); // spec 368d-C1: the company's own mappings (one company: no clause)
            });
        if (\App\Support\Company::single()) {
            return \App\Services\OrderEncode\OrderPages::scope($orders, 'PAGE')->distinct()->count('PAGE');
        }

        // Spec 380: one pass with no per-order lookup, kept per company (slowCount()).
        return self::slowCount(self::UNMAPPED_JNT_PAGES_KEY, fn () => count(
            \App\Services\OrderEncode\OrderPages::distinctValues($orders, 'macro_output.PAGE', 'macro_output.PAGE')));
    }

    /** Count of distinct `macro_output.PAGE` not in `page_sender_mappings.PAGE`. */
    private static function unmappedPagesForSender(): int
    {
        if (!Schema::hasTable('page_sender_mappings') || !Schema::hasTable('macro_output')) return 0;
        $orders = DB::table('macro_output')
            ->whereNotNull('PAGE')->where('PAGE', '!=', '')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('page_sender_mappings')
                  ->whereColumn('page_sender_mappings.PAGE', 'macro_output.PAGE');
                \App\Support\Company::scopeHost($q, 'page_sender_mappings.host_scope'); // spec 368d-C1: the company's own mappings (one company: no clause)
            });
        if (\App\Support\Company::single()) {
            return \App\Services\OrderEncode\OrderPages::scope($orders, 'PAGE')->distinct()->count('PAGE');
        }

        // Spec 380: one pass with no per-order lookup, kept per company (slowCount()).
        return self::slowCount(self::UNMAPPED_SENDER_PAGES_KEY, fn () => count(
            \App\Services\OrderEncode\OrderPages::distinctValues($orders, 'macro_output.PAGE', 'macro_output.PAGE')));
    }

    /** Count of distinct `macro_output.ITEM_NAME` not in `item_type_mappings.item_name`. */
    private static function unmappedItems(): int
    {
        if (!Schema::hasTable('item_type_mappings') || !Schema::hasTable('macro_output')) return 0;
        $orders = DB::table('macro_output')
            ->whereNotNull('ITEM_NAME')->where('ITEM_NAME', '!=', '')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                  ->from('item_type_mappings')->tap(fn ($q) => \App\Support\Company::scopeHost($q, 'item_type_mappings.host_scope'))
                  ->whereColumn('item_type_mappings.item_name', 'macro_output.ITEM_NAME');
            });
        if (\App\Support\Company::single()) {
            return \App\Services\OrderEncode\OrderPages::scope($orders, 'PAGE')->distinct()->count('ITEM_NAME');
        }

        // Spec 380: one pass with no per-order lookup, kept per company (slowCount()).
        return self::slowCount(self::UNMAPPED_ITEMS_KEY, fn () => count(
            \App\Services\OrderEncode\OrderPages::distinctValues($orders, 'macro_output.ITEM_NAME', 'macro_output.PAGE')));
    }

    /**
     * Spec 380: the three counts that read every order (unmapped items, sender pages and J&T account pages) are kept
     * per company for UNMAPPED_SECONDS, longer than the other badges (CACHE_SECONDS). forgetMappings() clears them on
     * a mapping write.
     */
    public const UNMAPPED_ITEMS_KEY = 'nav_badges:unmapped_items';
    public const UNMAPPED_SENDER_PAGES_KEY = 'nav_badges:unmapped_sender_pages';
    public const UNMAPPED_JNT_PAGES_KEY = 'nav_badges:unmapped_jnt_pages';
    public const UNMAPPED_SECONDS = 600;

    private static function slowCount(string $key, callable $count): int
    {
        return (int) \Illuminate\Support\Facades\Cache::remember($key . \App\Support\Company::cacheSuffix(), self::UNMAPPED_SECONDS, $count);
    }

    /**
     * Spec 380: after a write to $co's item type, sender or J&T page mappings (default: the current company), its slow
     * counts and its badge counts are read again on the next page. One company: nothing is cached, nothing to clear.
     */
    public static function forgetMappings(?string $co = null): void
    {
        $suffix = \App\Support\Company::cacheSuffix($co);
        foreach ([self::UNMAPPED_ITEMS_KEY, self::UNMAPPED_SENDER_PAGES_KEY, self::UNMAPPED_JNT_PAGES_KEY, self::CACHE_KEY] as $key) {
            \Illuminate\Support\Facades\Cache::forget($key . $suffix);
        }
        self::$cache = null;
    }

    /**
     * Count of REQUIRED fee_settings keys that have no record for the current
     * host scope. Schema columns: `setting_key`, `host_scope` (values are
     * 'likha' | 'incepxion' | '*' — short identifiers, not full domains).
     */
    private static function missingFeeSettings(): int
    {
        if (!Schema::hasTable('fee_settings')) return 0;
        $required = ['shipping_fee_per_order', 'cod_fee_rate', 'cod_fee_vat_rate'];
        // Map full hostname → short host_scope token used sa fee_settings rows.
        $scope = \App\Support\Company::current(); // spec 368: the signed-in user's company
        $found = DB::table('fee_settings')
            ->whereIn('setting_key', $required)
            ->whereIn('host_scope', [$scope, '*'])
            ->pluck('setting_key')
            ->unique()
            ->all();
        return count($required) - count(array_intersect($required, $found));
    }

    /** 1 if zero JNT accounts configured, else 0. Hard-required for waybill flow. */
    private static function noAccountsConfigured(): int
    {
        if (!Schema::hasTable('jnt_accounts')) return 0;
        return \App\Support\Company::table('jnt_accounts')->count() === 0 ? 1 : 0;
    }
}
