<?php

namespace Tests\Feature\PageSettings;

use App\Models\PageSetting;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Botcake\BotcakeApiTestCase;

/**
 * Spec 316 S-316.4: sa incepxion, ang page na "Supply Corner" ay null ang get() ng telesms.order_calls kahit "unchanged" ang
 * set() at may active na row. Phase 1: ang repro at ang mga hindi sanhi.
 *
 * Ang MySQL ay naghahambing ng LOWER(TRIM(page_name)) = ? sa collation ng column (utf8mb4_unicode_ci: hindi pinapansin ang
 * laki ng titik, ang accent, at ang espasyo sa dulo, at ang NBSP ay kapareho ng espasyo). Ang SQLite ng test ay byte-by-byte,
 * kaya sa repro ang LOWER ng SQLite ay pinapalitan ng function na gumagawa ng parehong hambing para sa NBSP at sa espasyo sa
 * dulo, gaya ng MySQL.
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
     * Ang repro: ang unang naitalang baybay ng page ay may NBSP sa dulo ("Supply Corner\u{00A0}", hal. kinopya mula sa
     * Facebook). Ang SQL ay tumutugma sa "Supply Corner" (kaya "unchanged" ang ikalawang set), pero ang set() ay sumusulat
     * sa baybay na iyon at ang forget() ng model ay ang cache key ng baybay na iyon ang binubura ("supply corner " na may
     * espasyo sa dulo), hindi ang key na binabasa ng get('Supply Corner').
     */
    public function test_S_316_4_1_repro_a_first_spelling_that_sql_matches_but_the_cache_key_does_not_reads_back_null(): void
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
        $again = $this->settings()->set(self::PAGE, 'telesms', 'order_calls', 'on', source: 'office');
        $this->assertSame('unchanged', $again['status']);
        $this->assertTrue((bool) $again['setting']->active);
        $this->assertSame(1, PageSetting::where('provider', 'telesms')->where('key', 'order_calls')->where('active', true)->count(), 'one active row');

        $this->nextRequest();
        $read = $this->settings()->get(self::PAGE, 'telesms', 'order_calls');
        fwrite(STDERR, "\nS-316.4.1 repro: get('Supply Corner', telesms, order_calls) right after the set = " . var_export($read, true) . "\n");
        $this->assertNull($read, 'the bug: the stale map under the key of "supply corner" is read');

        // Ang lumang map ay nawawala lang sa TTL ng cache (600 s): saka lang nababasa ang "on".
        $this->travel(PageSettings::CACHE_TTL + 1)->seconds();
        $this->nextRequest();
        $late = $this->settings()->get(self::PAGE, 'telesms', 'order_calls');
        fwrite(STDERR, 'S-316.4.1 repro: the same get() ' . (PageSettings::CACHE_TTL + 1) . ' s later = ' . var_export($late, true) . "\n");
        $this->assertSame('on', $late);
    }
}
