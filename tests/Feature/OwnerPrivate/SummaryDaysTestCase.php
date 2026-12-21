<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\ItemAliasResolver;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 326: one seeded dataset for /owner/private/item-summary, big enough to reach every heavy read of the
 * endpoint (orders and proceed per day, the pages seen, the ad spend, the J&T counts over end-60..end-1 through
 * page_sender_mappings, the projected RTS), with the awkward inputs the live data has: page names and senders in
 * mixed case and with spaces, COD strings with ₱, commas, ".00" and two pieces, a waybill on two days and twice on
 * one day, a day with a primary row but no live orders, a primary item that changes (streak), a price step that
 * breaks a streak, a tie on the end date, an excluded page, a page without a primary row (skipped), RTS / COGS / fee
 * history with back-fill. The clock is frozen at 2026-11-29 10:00 Manila (today); the 30-day range is
 * 2026-10-30..2026-11-28.
 *
 * The fixtures in fixtures/326 are the payloads of the code before spec 326 (3e244072) on this dataset, written by
 * SummaryDaysFixtureTest with OWNER_PRIVATE_326_FIXTURES=write. They are the "old full compute" the cases compare to.
 */
abstract class SummaryDaysTestCase extends MacroOutputTestCase
{
    public const TODAY = '2026-11-29';
    public const START = '2026-10-30';
    public const END   = '2026-11-28';
    protected const FIRST_DAY = '2026-09-25';
    protected const NOW = '2026-11-29 10:00:00';

    /** [label in daily_page_primary_item, macro PAGE spellings, ads page_name spellings, J&T sender names]. */
    protected const PAGES = [
        'alpha'   => ['Pahina Alpha',   ['Pahina Alpha', 'pahina alpha ', ' PAHINA ALPHA'], ['Pahina Alpha', 'pahina alpha '], ['Alpha Sender', 'alpha shop']],
        'beta'    => ['Pahina Beta',    ['Pahina Beta', 'PAHINA BETA'],                     ['Pahina Beta'],                   ['Beta Sender']],
        'gamma'   => ['Pahina Gamma',   ['Pahina Gamma ', 'pahina gamma'],                  [' Pahina Gamma', 'PAHINA GAMMA'], ['GAMMA Sender']],
        'delta'   => ['Pahina Delta',   ['Pahina Delta'],                                   ['Pahina Delta'],                  ['Delta Sender']],
        'epsilon' => ['Pahina Epsilon', ['Pahina Epsilon'],                                 ['Pahina Epsilon'],                ['Epsilon Sender']],
        'zeta'    => ['Pahina Zeta',    ['Pahina Zeta'],                                    ['Pahina Zeta'],                   []],
    ];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW, 'Asia/Manila'));

        Schema::create('from_jnts', function (Blueprint $t) {
            $t->id();
            $t->string('waybill_number')->nullable();
            $t->string('sender')->nullable();
            $t->string('item_name')->nullable();
            $t->string('cod')->nullable();
            $t->string('status')->nullable();
            $t->string('rts_reason')->nullable();
            $t->dateTime('submission_time')->nullable();
            $t->text('status_logs')->nullable();
            $t->timestamps();
        });
        Schema::create('page_sender_mappings', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE');
            $t->string('SENDER_NAME');
            $t->string('item_name')->nullable();
            $t->timestamps();
        });
        // The spec 326 migration (indexed, pre-normalised sender) runs where it exists; the code before 326 has none.
        foreach (glob(base_path('database/migrations/*_add_sender_norm_to_from_jnts.php')) as $file) {
            Artisan::call('migrate', ['--path' => 'database/migrations/' . basename($file), '--force' => true]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2026_05_04_000001_create_page_item_settings_log_table.php',
            'database/migrations/2026_05_15_140000_add_cogs_ceo_columns_to_page_item_settings_log.php',
            'database/migrations/2026_11_01_100000_add_source_to_page_item_settings_log.php',
            'database/migrations/2026_10_14_100000_seed_shipping_fee_per_order_m.php',
        ]);
    }

    /** The main item of a page on a day: [item, price as an integer]. */
    protected static function mainItem(string $page, string $day): array
    {
        return match ($page) {
            'alpha', 'delta' => ['1 x Zorblat Lamp', 599],
            'beta'           => $day < '2026-11-10' ? ['1 x Quillex Fan', 799] : ['2 x Quillex Fan', 1499],
            'gamma'          => ['1 x Mirro Bottle', $day === '2026-11-15' ? 399 : ((int) substr($day, 8, 2) % 3 === 0 ? 350 : 349)],
            default          => ['1 x Plain Cup', 199],
        };
    }

    /** Every day from FIRST_DAY to TODAY. */
    protected static function days(): array
    {
        $out = [];
        for ($d = Carbon::parse(self::FIRST_DAY); $d->toDateString() <= self::TODAY; $d->addDay()) $out[] = $d->toDateString();

        return $out;
    }

    protected function seedDataset(): void
    {
        $pageIdx = 0;
        foreach (self::PAGES as $page => [$label, $macroNames, $adsNames, $senders]) {
            $pageIdx++;
            foreach (self::days() as $dayIdx => $day) {
                [$item, $price] = self::mainItem($page, $day);
                $n = 4 + (($dayIdx * 5 + $pageIdx * 3) % 9);
                // A day with a primary row but no live orders: the stored count is the fallback.
                $live = !($page === 'alpha' && $day === '2026-11-20');
                $proceed = 0;
                if ($live) {
                    for ($i = 0; $i < $n; $i++) {
                        $proceed += $this->order($page, $macroNames[$i % count($macroNames)], $item, $price, $day, $i, $senders) ? 1 : 0;
                    }
                    if ($page === 'alpha' && $dayIdx % 4 === 1) {
                        // A second item on the page, never the primary.
                        $this->order($page, 'Pahina Alpha', '1 x Quillex Fan', 799, $day, 1, $senders);
                    }
                }
                if ($page !== 'zeta') {
                    DB::table('daily_page_primary_item')->insert([
                        'ts_date' => $day, 'page_label' => $label, 'page_key' => strtolower($label),
                        'primary_item' => $item, 'primary_item_key' => ItemAliasResolver::normalize($item),
                        'primary_orders' => $live ? $n : 7, 'total_orders_all' => $live ? $n : 7, 'primary_mode_cod' => $price,
                        'second_item' => null, 'second_orders' => null,
                        'is_tie' => ($page === 'delta' && $day === self::END) ? 1 : 0,
                    ]);
                }
                foreach ($adsNames as $k => $adsName) {
                    if ($page === 'gamma' && $dayIdx % 5 === 2) continue;   // days without ad spend
                    $spend = 300 + (($dayIdx * 37 + $pageIdx * 11 + $k * 101) % 900) + ($k * 0.5);
                    DB::table('ads_manager_reports')->insert([
                        'day' => $day, 'page_name' => $adsName,
                        'amount_spent_php' => $k === 0 ? '₱' . number_format($spend, 2) : (string) $spend,
                    ]);
                }
            }
            foreach ($senders as $s) {
                DB::table('page_sender_mappings')->insert(['PAGE' => $page === 'gamma' ? 'pahina gamma ' : $label, 'SENDER_NAME' => $s]);
            }
        }

        // A waybill on two days (11-05 and 11-06) and twice on one day (11-12).
        $w5 = DB::table('macro_output')->where('ts_date', '2026-11-05')->where('ITEM_NAME', '1 x Zorblat Lamp')->whereNotNull('waybill')->orderBy('id')->value('waybill');
        $id6 = DB::table('macro_output')->where('ts_date', '2026-11-06')->where('ITEM_NAME', '1 x Zorblat Lamp')->whereNotNull('waybill')->orderBy('id')->value('id');
        DB::table('macro_output')->where('id', $id6)->update(['waybill' => $w5]);
        $g12 = DB::table('macro_output')->where('ts_date', '2026-11-12')->where('ITEM_NAME', '1 x Mirro Bottle')->whereNotNull('waybill')->orderBy('id')->limit(2)->pluck('id');
        DB::table('macro_output')->where('id', $g12[1])->update(['waybill' => DB::table('macro_output')->where('id', $g12[0])->value('waybill')]);
        // A sender with no mapping and an empty sender.
        DB::table('from_jnts')->insert(['waybill_number' => 'WBNOMAP', 'sender' => 'Unknown Sender', 'item_name' => '1 x Zorblat Lamp', 'cod' => '599', 'status' => 'Delivered', 'submission_time' => '2026-11-10 10:00:00']);
        DB::table('from_jnts')->insert(['waybill_number' => 'WBNOSENDER', 'sender' => '  ', 'item_name' => '1 x Zorblat Lamp', 'cod' => '599', 'status' => 'Delivered', 'submission_time' => '2026-11-10 10:00:00']);

        DB::table('supply_excluded_pages')->insert(['page_name' => 'pahina epsilon']);

        $set = fn (string $page, string $item, ?float $rts, string $eff, ?int $cod, string $promo = '') => DB::table('page_item_settings')->insert([
            'page_name' => $page, 'item_name' => $item, 'rts_pct' => $rts, 'effective_date' => $eff,
            'comment' => 'seed', 'item_value_comment' => '', 'promo' => $promo, 'mode_cod_int' => $cod,
        ]);
        $set('Pahina Alpha', '1 x Zorblat Lamp', 25, '2026-10-01', 599);
        $set('Pahina Alpha', '1 x Zorblat Lamp', 28, '2026-11-15', 599);
        $set('Pahina Alpha', '1 x Zorblat Lamp', null, '2026-11-20', 599, 'B1T1');
        $set('Pahina Beta', '1 x Quillex Fan', 30, '2026-10-01', 799);
        $set('Pahina Beta', '2 x Quillex Fan', 33, '2026-11-12', 1499);
        $set('Pahina Gamma', '1 x Mirro Bottle', 18, '2026-10-15', 349);

        foreach ([['1 x Zorblat Lamp', '2026-10-01', 170, 180], ['1 x Zorblat Lamp', '2026-11-18', 175, 186],
            ['1 x Quillex Fan', '2026-10-01', 240, 250], ['2 x Quillex Fan', '2026-11-01', 470, 480],
            ['1 x Mirro Bottle', '2026-10-20', 90, 95]] as [$item, $d, $cogs, $ceo]) {
            DB::table('cogs')->insert(['item_name' => $item, 'date' => $d, 'unit_cost' => $cogs]);
            DB::table('cogs_ceo')->insert(['item_name' => $item, 'date' => $d, 'unit_cost' => $ceo]);
        }
        DB::table('fee_settings')->insert([
            'setting_key' => 'shipping_fee_per_order', 'setting_value' => 35, 'effective_date' => '2026-11-10',
            'host_scope' => 'likha', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $wrap = fn (array $m) => array_map(fn ($p) => ['p' => $p, 'n' => 100], $m);
        $pooled = [];
        for ($age = 0; $age <= 14; $age++) $pooled[$age] = round(0.05 + $age * 0.03, 4);
        DB::table('app_settings')->updateOrInsert(['key' => 'rts_projection_rates'], ['value' => json_encode([
            'learned_at' => '2026-11-29 03:30:00',
            'pooled'     => $wrap($pooled),
            'items'      => ['pahina alpha||1 x zorblat lamp' => $wrap([0 => 0.2, 1 => 0.25, 2 => 0.3, 3 => 0.33, 4 => 0.36, 5 => 0.4])],
        ])]);
    }

    /** One macro_output order (and its J&T row when it was shipped). Returns whether it is a proceed order. */
    private function order(string $page, string $pageName, string $item, int $price, string $day, int $i, array $senders): bool
    {
        $seq = ++$this->seq;
        $pending = $i % 5 === 0 || $i % 7 === 3;
        $status = $pending ? ($i % 7 === 3 ? 'Hold' : 'Pending') : ['Proceed', 'PROCEED ', ' pro_ceed', 'Pro ceed'][$i % 4];
        $cod = match (true) {
            $i % 9 === 4 => (string) ($price * 2),
            $i % 6 === 1 => '₱' . $price,
            $i % 6 === 2 => number_format($price),
            $i % 6 === 3 => $price . '.00',
            default      => (string) $price,
        };
        $shipped = !$pending && $day <= '2026-11-27' && $senders;
        $wb = $shipped ? 'WB' . $seq : ($i % 2 ? null : '');
        DB::table('macro_output')->insert([
            'PAGE' => $pageName, 'ITEM_NAME' => $item, 'STATUS' => $status, 'COD' => $cod, 'waybill' => $wb, 'ts_date' => $day,
            'TIMESTAMP' => sprintf('%02d:%02d %s', 8 + $i % 10, ($i * 7) % 60, Carbon::parse($day)->format('d-m-Y')),
        ]);
        if ($shipped && $seq % 10 !== 0) {
            $sub = Carbon::parse($day . ' 09:00:00')->addDay()->addHours($seq % 8);
            $age = (int) floor((Carbon::parse(self::NOW)->timestamp - $sub->timestamp) / 86400);
            $sender = $senders[$seq % count($senders)];
            $sender = match ($seq % 3) { 0 => strtoupper($sender), 1 => ' ' . strtolower($sender) . ' ', default => $sender };
            $k = $seq % 10;
            [$jStatus, $reason] = match (true) {
                $age >= 12 => [[ 'Returned', 'Returned', 'For Return', 'Delivered', 'Delivered', 'Delivered', 'Delivered', 'Delivered', 'Delivered', 'Delivered'][$k], null],
                $age >= 4  => [['In Transit', 'Delivered', 'For Return', 'Delivered', 'Delivering', 'In Transit', 'Delivered', 'RTS Reported', 'Delivered', 'In Transit'][$k], $k === 5 ? 'Refused' : null],
                default    => [['In Transit', 'Delivering', 'In Transit', 'Picked Up', 'In Transit', 'Delivering', 'In Transit', 'In Transit', 'Delivered', 'In Transit'][$k], $k === 2 ? 'No one home' : null],
            };
            DB::table('from_jnts')->insert([
                'waybill_number' => $wb, 'sender' => $sender, 'item_name' => $seq % 4 === 0 ? strtolower($item) : $item,
                'cod' => $cod, 'status' => $jStatus, 'rts_reason' => $reason, 'submission_time' => $sub->toDateTimeString(),
            ]);
        }

        return !$pending;
    }

    /** Scenario: an import that changes only Nov 28's orders (a status, three new orders, an item). */
    protected function changeNov28Orders(): void
    {
        $id = DB::table('macro_output')->where('ts_date', self::END)->where('STATUS', 'Pending')->where('PAGE', 'like', '%lpha%')->orderBy('id')->value('id');
        DB::table('macro_output')->where('id', $id)->update(['STATUS' => 'Proceed']);
        for ($i = 0; $i < 3; $i++) {
            DB::table('macro_output')->insert(['PAGE' => 'Pahina Alpha', 'ITEM_NAME' => '1 x Zorblat Lamp', 'STATUS' => 'Proceed', 'COD' => '599', 'waybill' => 'WBX' . $i, 'ts_date' => self::END]);
        }
        $beta = DB::table('macro_output')->where('ts_date', self::END)->where('ITEM_NAME', '2 x Quillex Fan')->orderByDesc('id')->value('id');
        DB::table('macro_output')->where('id', $beta)->update(['ITEM_NAME' => '1 x Quillex Fan', 'COD' => '799']);
        DB::table('daily_page_primary_item')->where('ts_date', self::END)->where('page_key', 'pahina alpha')
            ->update(['primary_orders' => DB::raw('primary_orders + 3'), 'total_orders_all' => DB::raw('total_orders_all + 3')]);
    }

    /** Scenario: two more orders today. */
    protected function addTodayOrders(): void
    {
        foreach (['Proceed', 'Pending'] as $s) {
            DB::table('macro_output')->insert(['PAGE' => 'Pahina Alpha', 'ITEM_NAME' => '1 x Zorblat Lamp', 'STATUS' => $s, 'COD' => '599', 'waybill' => null, 'ts_date' => self::TODAY]);
        }
    }

    /** Scenario: the CEO saves a new COGS for the lamp from Nov 25 (the real save endpoint). */
    protected function saveCogs(): void
    {
        $this->actingAs($this->user('CEO', 'ceo-save@example.test'));
        $this->postJson('/owner/private/item-setting', [
            'scope' => 'cogs', 'page_name' => 'Pahina Alpha', 'item_name' => '1 x Zorblat Lamp', 'effective_date' => '2026-11-25',
            'item_value' => 182, 'item_value_ceo' => 190, 'item_value_comment' => 'new cost',
        ])->assertOk();
    }

    /** Scenario: the CEO saves a new RTS for Alpha's lamp from Nov 5 (the real save endpoint). */
    protected function saveRts(): void
    {
        $this->actingAs($this->user('CEO', 'ceo-save2@example.test'));
        $this->postJson('/owner/private/item-setting', [
            'scope' => 'rts', 'page_name' => 'Pahina Alpha', 'item_name' => '1 x Zorblat Lamp', 'rts_pct' => 31,
            'comment' => 'new rts', 'rts_basis' => 'updated', 'mode_cod_int' => 599, 'effective_date' => '2026-11-05',
        ])->assertOk();
    }

    /** The scenarios with a fixture: name => [role, query]. */
    protected static function views(): array
    {
        return [
            'ceo-30'        => ['CEO', ['start_date' => self::START, 'end_date' => self::END]],
            'marketing-30'  => ['Marketing', ['start_date' => self::START, 'end_date' => self::END]],
            'ceo-7'         => ['CEO', ['start_date' => '2026-11-22', 'end_date' => self::END]],
            'ceo-30-today'  => ['CEO', ['start_date' => self::START, 'end_date' => self::END, 'partial_date' => self::TODAY]],
            'ceo-1'         => ['CEO', ['start_date' => self::END, 'end_date' => self::END]],
        ];
    }

    /** The raw item-summary response for a role and a query. */
    protected function summary(string $role, array $query): \Illuminate\Testing\TestResponse
    {
        $email = strtolower($role) . '-view@example.test';
        $this->actingAs(\App\Models\User::where('email', $email)->first() ?? $this->user($role, $email));

        return $this->getJson('/owner/private/item-summary?' . http_build_query($query));
    }

    /** The payload without what changes per call (cached_at, _cache), floats to 6 decimals, keys sorted. */
    protected static function normal(array $payload): array
    {
        unset($payload['cached_at'], $payload['_cache']);
        $walk = function ($v) use (&$walk) {
            if (is_float($v)) return round($v, 6);
            if (!is_array($v)) return $v;
            $out = array_map($walk, $v);
            // rts_basis (spec 358) is a display tag that did not exist when the fixtures were written;
            // it changes no number, so the old payloads are compared without it. adspent_last_day (spec 386) is a new
            // field too: the 1D day's spend, already inside the fixtures' PROF(1D); AdspentOneDayTest checks it.
            // pricing_ai and pricing_ai_checks (spec 457) are added when the answer goes out, from the stored Promo (AI)
            // analysis, not computed from these days; PricingColumn457Test checks them.
            if (!array_is_list($out)) unset($out['rts_basis'], $out['adspent_last_day'], $out['pricing_ai'], $out['pricing_ai_checks']);
            if (!array_is_list($out)) ksort($out);

            return $out;
        };

        return $walk($payload);
    }

    protected static function fixturePath(string $name): string
    {
        return __DIR__ . '/fixtures/326/' . $name . '.json';
    }

    protected static function fixture(string $name): array
    {
        return json_decode(file_get_contents(self::fixturePath($name)), true, 512, JSON_THROW_ON_ERROR);
    }
}
