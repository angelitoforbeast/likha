<?php

namespace Tests\Feature\PageSettings;

use App\Models\PageSetting;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Botcake\BotcakeApiTestCase;

/**
 * Spec 316 S-316.4: sa incepxion, ang page na "Supply Corner" ay null ang get() ng telesms.order_calls kahit "unchanged" ang
 * set() at may active na row. Phase 1: ang repro at ang mga hindi sanhi (S-316.4.1); Phase 2: ang mga regression (S-316.4.2).
 *
 * Ang MySQL ay naghahambing ng LOWER(TRIM(page_name)) = ? sa collation ng column (utf8mb4_unicode_ci: hindi pinapansin ang
 * laki ng titik, ang accent, at ang espasyo sa dulo, at ang NBSP ay kapareho ng espasyo). Ang SQLite ng test ay byte-by-byte,
 * kaya sa test ng baybay ang LOWER ng SQLite ay pinapalitan ng function na gumagawa ng parehong hambing para sa NBSP at sa
 * espasyo sa dulo, gaya ng MySQL.
 */
class SupplyCornerReadBackTest extends BotcakeApiTestCase
{
    private const PAGE = 'Supply Corner';

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    /** Bagong request o job: ang memo ay nawawala, ang cache ay naiiwan. */
    private function nextRequest(): void
    {
        app()->forgetScopedInstances();
    }

    /** Ang hambing ng MySQL (unicode_ci) para sa NBSP at sa espasyo sa dulo, sa LOWER ng SQLite. */
    private function mysqlLikeCompare(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('LOWER', fn ($s) => $s === null ? null
            : rtrim(str_replace("\u{00A0}", ' ', mb_strtolower((string) $s, 'UTF-8')), ' '), 1);
    }

    /**
     * Ang sabay na pagbasa ng ibang proseso: pagkatapos tumakbo ang SELECT ng mambabasa (DB::listen, kapag nakuha na ang mga
     * row nito), saka tumatakbo ang set() ng office (commit at forget); saka lang naglalagay sa cache ang mambabasa.
     */
    private function officeSetsDuringTheNextRead(): \stdClass
    {
        $state = (object) ['armed' => true, 'status' => null];
        DB::listen(function ($q) use ($state) {
            if (!$state->armed || !str_contains($q->sql, 'from "page_settings"') || !str_contains($q->sql, '"is_secret"')) return;
            $state->armed = false;
            $state->status = (new PageSettings)->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office')['status'];
        });

        return $state;
    }

    private function countQueries(): \stdClass
    {
        $n = (object) ['count' => 0];
        DB::listen(function ($q) use ($n) {
            if (str_contains($q->sql, 'page_settings')) $n->count++;
        });

        return $n;
    }

    public function test_S_316_4_1_supply_corner_on_a_fresh_db_reads_back_on_after_set_and_again_after_unchanged(): void
    {
        Cache::flush();
        $this->assertNull($this->settings()->get(self::PAGE, 'telesms', 'order_calls'), 'warm cache before the set');

        $this->assertSame('created', $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office')['status']);
        $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        $this->nextRequest();
        $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'), 'next request, from the cache');

        $this->assertSame('unchanged', $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office')['status']);
        $this->nextRequest();
        $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
    }

    /**
     * Ang hiniling ng reviewer: ang 2 s na memo sa parehong proseso, at ang saved event. Ang get() sa parehong proseso
     * kaagad pagkatapos ng set() ay "on" (binubura ng forget() ang memo at ang cache), at ang sulat ay laging dumadaan sa
     * model (walang query-builder na sulat sa page_settings sa app/), kaya laging may forget.
     */
    public function test_S_316_4_1_the_same_process_memo_and_the_saved_event_are_not_the_cause(): void
    {
        Cache::flush();
        $s = $this->settings();
        $this->assertNull($s->get(self::PAGE, 'telesms', 'order_calls'), 'memo and cache warm, no telesms');
        $this->assertTrue(Cache::has(PageSettings::cacheKey(self::PAGE)));

        $s->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office');
        $this->assertFalse(Cache::has(PageSettings::cacheKey(self::PAGE)), 'the saved event cleared the cache key the reader uses');
        $this->assertSame('on', $s->get(self::PAGE, 'telesms', 'order_calls'), 'same instance, within the 2 s memo');
    }

    public function test_S_316_4_1_no_key_rule_or_page_rule_touches_telesms_order_calls_or_supply_corner(): void
    {
        $this->assertFalse(PageSettings::isSystemKey('telesms.order_calls'));
        $this->assertFalse(PageSettings::isDetailKey('telesms.order_calls'));
        $this->assertFalse(PageSettings::keyLike('telesms', 'order_calls'));
        $this->assertNull($this->settings()->validate(self::PAGE, 'telesms', 'order_calls', 'on'));
        $this->assertSame('supply corner', $this->settings()->pageKey(self::PAGE));
        $this->assertSame(PageSettings::cacheKey(self::PAGE), PageSettings::cacheKey(' SUPPLY  corner '));
    }

    /**
     * Ang sanhi (Phase 1, pagkatapos ng datos ng reviewer: iisang baybay, "Supply Corner"): isang pagbasa na nag-query BAGO
     * ang commit ng set() at nag-cache PAGKATAPOS ng forget() nito. Bago ang ayos (2ed68f27): ang lumang map ay naka-cache at
     * binabasa ng lahat nang 600 s, at ang "unchanged" na ulit ay walang binubura. Ang regression: ang lumang map ay may
     * lumang generation, kaya ang susunod na request ay "on" agad, at ang ulit na set ay "on" din.
     */
    public function test_S_316_4_2_a_read_that_queried_before_the_set_committed_no_longer_caches_the_old_map(): void
    {
        PageSetting::create(['page_name' => self::PAGE, 'provider' => 'botcake', 'key' => 'page_id', 'value' => '7001', 'is_secret' => false, 'active' => true]);
        Cache::flush();
        $this->nextRequest();
        $office = $this->officeSetsDuringTheNextRead();

        // Ang mambabasa (bot): miss → ang SELECT nito (lumang estado) → [set ng office] → put. Ang sagot nito mismo ay ang luma.
        $this->assertNull($this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        $this->assertSame('created', $office->status, 'the office set ran inside the window');

        $this->nextRequest();
        $read = $this->settings()->get(self::PAGE, 'telesms', 'order_calls');
        fwrite(STDERR, "\nS-316.4.2 race: get() in the next request = " . var_export($read, true) . "\n");
        $this->assertSame('on', $read, 'the map read before the write is not served');

        $this->nextRequest();
        $this->assertSame('unchanged', $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office')['status']);
        $this->nextRequest();
        $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
    }

    /** Ang lumang map na naka-cache pa (hal. naiwan ng isang lumang pagbasa): ang "unchanged" na set ay nagpapagaling. */
    public function test_S_316_4_2_an_unchanged_set_clears_a_stale_cached_map(): void
    {
        $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office');
        Cache::flush();
        // Ang lumang map (walang telesms) ay naka-cache sa paraan ng bawat bersyon: ang pagbasa bago ang set ay naglalagay nito.
        PageSetting::where('provider', 'telesms')->update(['active' => false]);
        $this->nextRequest();
        $this->assertNull($this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        PageSetting::where('provider', 'telesms')->update(['active' => true]); // query builder: walang saved event, walang forget
        $this->nextRequest();
        $this->assertNull($this->settings()->get(self::PAGE, 'telesms', 'order_calls'), 'the stale map is served until a write');

        $this->nextRequest();
        $this->assertSame('unchanged', $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office')['status']);
        $this->nextRequest();
        $read = $this->settings()->get(self::PAGE, 'telesms', 'order_calls');
        fwrite(STDERR, "\nS-316.4.2 unchanged: get() after an unchanged set over a stale map = " . var_export($read, true) . "\n");
        $this->assertSame('on', $read);
    }

    /** Ang hiniling ng reviewer: ang karaniwang basa ay naka-cache sa pagitan ng mga sulat (walang dagdag na query). */
    public function test_S_316_4_2_a_normal_read_stays_cached_between_writes(): void
    {
        $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office');
        Cache::flush();
        $q = $this->countQueries();

        $this->nextRequest();
        $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        $this->assertSame(1, $q->count, 'the first read: one query');
        foreach (range(1, 3) as $i) {
            $this->nextRequest();
            $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
            $this->assertSame('on', $this->settings()->get(' supply  CORNER ', 'telesms', 'order_calls'));
        }
        $this->assertSame(1, $q->count, 'every later request: from the cache, no query');

        // Isang sulat: isang query lang ulit, saka naka-cache na naman.
        $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'off', source: 'office');
        $before = $q->count;
        $this->nextRequest();
        $this->assertSame('off', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        $this->nextRequest();
        $this->assertSame('off', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        $this->assertSame($before + 1, $q->count);
    }

    /** Ang pagbasa sa loob ng bukas na transaction ay hindi naglalagay sa cache (ang snapshot nito ay maaaring mas luma sa commit). */
    public function test_S_316_4_2_a_read_inside_an_open_transaction_is_not_cached(): void
    {
        Cache::flush();
        $this->nextRequest();
        DB::transaction(function () {
            $this->assertNull($this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
            $this->assertFalse(Cache::has(PageSettings::cacheKey(self::PAGE)), 'no put inside the transaction');
        });
        $this->nextRequest();
        $this->assertNull($this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        $this->assertTrue(Cache::has(PageSettings::cacheKey(self::PAGE)), 'outside it, cached as before');
    }

    /** Ang preload() ay sumusunod din sa generation: ang map na binasa bago ang sulat ay hindi tinatanggap, ang bago ay oo. */
    public function test_S_316_4_2_preload_takes_only_a_map_of_the_current_generation(): void
    {
        PageSetting::create(['page_name' => self::PAGE, 'provider' => 'botcake', 'key' => 'page_id', 'value' => '7001', 'is_secret' => false, 'active' => true]);
        Cache::flush();
        $this->nextRequest();
        $this->officeSetsDuringTheNextRead();
        $this->settings()->get(self::PAGE, 'botcake', 'page_id'); // ang mambabasa na may lumang map

        $q = $this->countQueries();
        $this->nextRequest();
        $this->settings()->preload([self::PAGE]);
        $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        $this->assertSame(1, $q->count, 'the old map is refused: one bulk query');

        $this->nextRequest();
        $this->settings()->get(self::PAGE, 'telesms', 'order_calls'); // ang bago ay inilalagay sa cache
        $this->nextRequest();
        $this->settings()->preload([self::PAGE]);
        $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
        $this->assertSame(2, $q->count, 'the current map is taken from the cache: no query');
    }

    /**
     * Ang latent na rule (hindi ito ang insidente, ayon sa datos ng incepxion): ang unang naitalang baybay ay may NBSP sa
     * dulo ("Supply Corner\u{00A0}"). Ang SQL ay tumutugma sa "Supply Corner", pero ang set() ay sumusulat sa baybay na iyon
     * at ang forget() ng model ay ang cache key ng baybay na iyon lang ang binubura. Bago ang ayos: null hanggang sa TTL.
     * Ang regression: binubura rin ng set() ang key ng ibinigay na pangalan, kaya "on" agad.
     */
    public function test_S_316_4_2_a_first_spelling_that_sql_matches_but_the_cache_key_does_not_reads_back_on(): void
    {
        $this->mysqlLikeCompare();
        PageSetting::create(['page_name' => "Supply Corner\u{00A0}", 'provider' => 'botcake', 'key' => 'page_id', 'value' => '7001', 'is_secret' => false, 'active' => true]);
        Cache::flush();
        $this->nextRequest();

        // Ang page ay binabasa (hal. ng bot) bago ang set: ang map na walang telesms ay naka-cache sa key ng "supply corner".
        $this->assertSame('7001', $this->settings()->get(self::PAGE, 'botcake', 'page_id'));
        $this->assertNull($this->settings()->get(self::PAGE, 'telesms', 'order_calls'));

        $first = $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office');
        $this->assertSame('created', $first['status']);
        $this->assertSame("Supply Corner\u{00A0}", $first['setting']->page_name, 'written under the first recorded spelling');
        $this->assertNotSame(PageSettings::cacheKey(self::PAGE), PageSettings::cacheKey($first['setting']->page_name), 'two cache keys');

        $this->nextRequest();
        $read = $this->settings()->get(self::PAGE, 'telesms', 'order_calls');
        fwrite(STDERR, "\nS-316.4.2 spelling: get('Supply Corner', telesms, order_calls) right after the set = " . var_export($read, true) . "\n");
        $this->assertSame('on', $read);

        $this->nextRequest();
        $this->assertSame('unchanged', $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office')['status']);
        $this->nextRequest();
        $this->assertSame('on', $this->settings()->get(self::PAGE, 'telesms', 'order_calls'));
    }
}
