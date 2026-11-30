<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SummaryDays;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;

/**
 * Spec 332, S-332.2: the J&T counts of /owner/private start from the submission dates (from_jnts is grouped by its own
 * columns over the range, then joined to the sender mappings) and give exactly the rows of the query before spec 332,
 * which is kept here only. Duplicate mappings count a parcel once per mapping row, as before.
 */
class JntDateFirstTest extends SummaryDaysTestCase
{
    private const LAST = '2026-11-27';

    private const STATUSES = [
        'Delivered', 'DELIVERED', 'Delivering', 'Returned', 'returned - delivered to sender', 'For Return', 'RTS Reported',
        'rts', 'In Transit', 'IN TRANSIT', 'Transit return', 'Picked Up', '', null,
    ];
    private const SENDERS = [
        'Alpha Sender', ' alpha sender ', 'ALPHA SENDER', 'Two Pages', 'shop one', 'Shop Two', 'Dup Sender', ' DUP SENDER',
        "\tTab Sender", 'Señor Shop', 'No Page', 'Not Mapped', '', '   ', null,
    ];
    private const ITEMS = ['1 x Lamp', ' 1 X LAMP ', '2 x Fan', '1  x Lamp', '', '  ', null];
    private const CODS = ['599', '₱599', '₱ 1,499.00', '1,499', ' 599 ', '599.49', '599.50', '5 99', '0', '-20', 'abc', '', '  ', null];
    private const REASONS = [null, '', '  ', 'Refused'];

    protected function setUp(): void
    {
        parent::setUp();
        // As on MySQL (migration 2026_01_23_221803).
        DB::statement('CREATE INDEX idx_from_jnts_submission_time ON from_jnts (submission_time)');
        // Mappings with no page or no sender can be null here.
        Schema::drop('page_sender_mappings');
        Schema::create('page_sender_mappings', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->string('SENDER_NAME')->nullable();
            $t->string('item_name')->nullable();
            $t->timestamps();
        });
    }

    /** SummaryDays::jntQuery as it was before spec 332 (30efeeca), verbatim. */
    private static function oldQuery(string $from, string $to): Builder
    {
        $norm = Schema::hasColumn('from_jnts', 'sender_norm');
        $jntCodClean = "CAST(REPLACE(REPLACE(REPLACE(COALESCE(fj.cod,''), '₱',''), ',', ''), ' ', '') AS DECIMAL(18,2))";

        return DB::table('from_jnts as fj')
            ->join('page_sender_mappings as psm', function ($join) use ($norm) {
                $join->on(
                    $norm ? 'fj.sender_norm' : DB::raw("LOWER(TRIM(COALESCE(fj.sender,'')))"),
                    '=',
                    DB::raw("LOWER(TRIM(COALESCE(psm.`SENDER_NAME`,'')))")
                );
            })
            ->where(fn ($q) => $q->where('fj.submission_time', '>=', $from)
                ->where('fj.submission_time', '<', date('Y-m-d', strtotime($to . ' +1 day')))
                ->whereRaw('DATE(fj.submission_time) BETWEEN ? AND ?', [$from, $to]))
            ->whereRaw("TRIM(COALESCE(fj.sender,'')) != ''")
            ->whereRaw("TRIM(COALESCE(fj.item_name,'')) != ''")
            ->whereNotNull('fj.status')
            ->whereRaw("TRIM(COALESCE(psm.`PAGE`,'')) != ''")
            ->selectRaw("
                DATE(fj.submission_time)                AS d,
                LOWER(TRIM(COALESCE(psm.`PAGE`,'')))    AS page_key,
                LOWER(TRIM(COALESCE(fj.item_name,'')))  AS item_key,
                ROUND($jntCodClean)                     AS cod_val,
                COUNT(*) AS total,
                SUM(CASE
                    WHEN LOWER(fj.status) LIKE '%return%' OR LOWER(fj.status) LIKE '%rts%' THEN 1
                    WHEN TRIM(COALESCE(fj.rts_reason,'')) <> ''
                         AND LOWER(fj.status) NOT LIKE '%delivered%'
                         AND LOWER(fj.status) NOT LIKE '%returned%' THEN 1
                    ELSE 0 END) AS rts_cnt,
                SUM(CASE WHEN LOWER(fj.status) LIKE '%delivered%' THEN 1 ELSE 0 END) AS del_cnt,
                SUM(CASE WHEN LOWER(fj.status) LIKE '%transit%'   THEN 1 ELSE 0 END) AS transit_cnt
            ")
            ->groupByRaw("DATE(fj.submission_time), LOWER(TRIM(COALESCE(psm.`PAGE`,''))) , LOWER(TRIM(COALESCE(fj.item_name,''))), ROUND($jntCodClean)");
    }

    /** The rows with the counts as integers (MySQL gives a SUM as a decimal string), in one order. */
    private static function rows(Builder $q): array
    {
        $out = [];
        foreach ($q->get() as $r) {
            $out[] = [
                (string) $r->d, (string) $r->page_key, (string) $r->item_key, (float) $r->cod_val,
                (int) $r->total, (int) $r->rts_cnt, (int) $r->del_cnt, (int) $r->transit_cnt,
            ];
        }
        sort($out);

        return $out;
    }

    /** Exactly the same rows. A failure shows the first rows that differ (a diff of thousands of rows takes minutes). */
    private function assertSameRows(array $old, array $new): void
    {
        $line = fn (array $r) => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $o = array_map($line, $old);
        $n = array_map($line, $new);
        $this->assertSame([], array_slice(array_values(array_diff($o, $n)), 0, 5), 'rows only the old query gives');
        $this->assertSame([], array_slice(array_values(array_diff($n, $o)), 0, 5), 'rows only the new read gives');
        $this->assertCount(count($old), $new);
        $this->assertTrue($old === $new, 'the same rows, value for value');
    }

    private function seedMappings(): void
    {
        foreach ([
            ['Pahina Alpha', 'Alpha Sender'],
            ['Pahina Two A', 'Two Pages'], [' PAHINA TWO B ', ' two pages '],             // one sender, two pages
            ['Pahina Shops', 'Shop One'], ['pahina shops ', 'SHOP TWO'],                  // several senders, one page
            ['Pahina Dup', 'Dup Sender'], ['Pahina Dup', 'Dup Sender'], ['Pahina Dup', 'Dup Sender'],   // exact duplicates
            [' pahina DUP', ' dup SENDER '],                                              // the same pair in another spelling
            ['Pahina Tab', "\tTab Sender"], ['Pahina Tab 2', 'Tab Sender'],
            ['Pahina Señor', 'Señor Shop'],
            ['', 'No Page'], ['   ', 'No Page'], [null, 'No Page'], [null, 'Alpha Sender'],   // no page
            ['Pahina Empty', ''], ['Pahina Empty', '  '], ['Pahina Empty', null],         // no sender
            ['Pahina Nothing', 'Never Sends'],
        ] as [$page, $sender]) {
            DB::table('page_sender_mappings')->insert(['PAGE' => $page, 'SENDER_NAME' => $sender]);
        }
    }

    /**
     * Every sender × every status on each of 33 days (the 31 compared and one more on each side), with items, COD
     * values and reasons drawn with a fixed seed, and times on the first and the last second of the day.
     */
    private function seedParcels(): void
    {
        mt_srand(332);
        $pick = fn (array $of) => $of[mt_rand(0, count($of) - 1)];
        $rows = [];
        $first = Carbon::parse(self::LAST)->subDays(31);
        for ($i = 0; $i < 33; $i++) {
            $day = $first->copy()->addDays($i)->toDateString();
            foreach (self::SENDERS as $s => $sender) {
                foreach (self::STATUSES as $k => $status) {
                    $rows[] = [
                        'sender' => $sender, 'item_name' => $pick(self::ITEMS), 'cod' => $pick(self::CODS),
                        'status' => $status, 'rts_reason' => $pick(self::REASONS),
                        'submission_time' => $day . ' ' . ['00:00:00', '23:59:59', '12:34:56'][($s + $k) % 3],
                    ];
                }
            }
        }
        $rows[] = ['sender' => 'Alpha Sender', 'item_name' => '1 x Lamp', 'cod' => '599', 'status' => 'Delivered', 'rts_reason' => null, 'submission_time' => null];
        foreach (array_chunk($rows, 100) as $chunk) DB::table('from_jnts')->insert($chunk);
    }

    private static function firstDay(int $days): string
    {
        return Carbon::parse(self::LAST)->subDays($days - 1)->toDateString();
    }

    public static function lengths(): array
    {
        return ['1 day' => [1], '7 days' => [7], '31 days' => [31]];
    }

    private function dropSenderNorm(): void
    {
        $m = require glob(base_path('database/migrations/*_add_sender_norm_to_from_jnts.php'))[0];
        $m->down();
        $this->assertFalse(Schema::hasColumn('from_jnts', 'sender_norm'));
    }

    #[DataProvider('lengths')]
    public function test_S_332_2_1_the_new_read_gives_the_rows_of_the_old_query(int $days): void
    {
        $this->seedMappings();
        $this->seedParcels();
        $this->assertTrue(Schema::hasColumn('from_jnts', 'sender_norm'));

        $old = self::rows(self::oldQuery(self::firstDay($days), self::LAST));
        $new = self::rows(SummaryDays::jntQuery(self::firstDay($days), self::LAST));
        $this->assertSameRows($old, $new);

        // The data reaches what it should: every day, every page that can match, no page or sender that cannot.
        $this->assertCount($days, array_unique(array_column($old, 0)));
        $pages = array_values(array_unique(array_column($old, 1)));
        sort($pages);
        $this->assertSame(['pahina alpha', 'pahina dup', 'pahina señor', 'pahina shops', 'pahina tab', 'pahina two a', 'pahina two b'], $pages);
        foreach ([4, 5, 6, 7] as $count) $this->assertGreaterThan(0, array_sum(array_column($old, $count)));
        // One row per day, page, item and COD.
        $this->assertCount(count($new), array_unique(array_map(fn ($r) => json_encode(array_slice($r, 0, 4)), $new)));
    }

    public function test_S_332_2_1_a_duplicate_mapping_counts_its_parcels_again(): void
    {
        $this->seedMappings();
        $this->seedParcels();

        $parcels = DB::table('from_jnts')->whereRaw("LOWER(TRIM(sender)) = 'dup sender'")->whereNotNull('status')
            ->whereRaw("TRIM(COALESCE(item_name,'')) != ''")
            ->where('submission_time', '>=', self::LAST . ' 00:00:00')->where('submission_time', '<=', self::LAST . ' 23:59:59')->count();
        $this->assertGreaterThan(0, $parcels);

        // Three exact duplicates and the same pair in another spelling: four mapping rows, so four times each parcel.
        foreach ([self::oldQuery(self::LAST, self::LAST), SummaryDays::jntQuery(self::LAST, self::LAST)] as $q) {
            $dup = array_filter(self::rows($q), fn ($r) => $r[1] === 'pahina dup');
            $this->assertSame(4 * $parcels, array_sum(array_column($dup, 4)));
        }
    }

    public function test_S_332_2_2_no_parcels_or_no_mappings_give_no_rows(): void
    {
        $this->seedMappings();
        $this->assertSame([], self::rows(SummaryDays::jntQuery(self::firstDay(31), self::LAST)), 'no from_jnts rows');

        $this->seedParcels();
        DB::table('page_sender_mappings')->delete();
        $this->assertSame([], self::rows(self::oldQuery(self::firstDay(31), self::LAST)));
        $this->assertSame([], self::rows(SummaryDays::jntQuery(self::firstDay(31), self::LAST)), 'no mappings');
    }

    #[DataProvider('lengths')]
    public function test_S_332_2_2_a_database_without_sender_norm_gives_the_same_rows(int $days): void
    {
        $this->seedMappings();
        $this->seedParcels();
        $with = self::rows(SummaryDays::jntQuery(self::firstDay($days), self::LAST));
        $this->dropSenderNorm();

        $q = SummaryDays::jntQuery(self::firstDay($days), self::LAST);
        $this->assertStringNotContainsString('sender_norm', $q->toSql());
        $new = self::rows($q);
        $this->assertNotEmpty($new);
        $this->assertSameRows(self::rows(self::oldQuery(self::firstDay($days), self::LAST)), $new);
        $this->assertSameRows($with, $new);
    }

    public function test_S_332_2_3_the_date_range_is_inside_the_grouped_part_before_the_join(): void
    {
        $this->seedMappings();
        $this->seedParcels();

        foreach (['with sender_norm', 'without sender_norm'] as $case) {
            if ($case === 'without sender_norm') $this->dropSenderNorm();
            $q = SummaryDays::jntQuery(self::firstDay(31), self::LAST);
            $sql = strtolower(preg_replace('/\s+/', ' ', str_replace(['"', '`'], '', $q->toSql())));

            // from ( from_jnts by date, grouped ) as j, then the mappings.
            $this->assertSame(1, preg_match('/ from \((select .+? group by .+?)\) as j inner join page_sender_mappings as psm on /', $sql, $m), $case . ': ' . $sql);
            $inner = $m[1];
            $this->assertStringContainsString('from from_jnts as fj where fj.submission_time >= ? and fj.submission_time < ?', $inner, $case);
            $this->assertStringNotContainsString('page_sender_mappings', $inner, $case);
            $this->assertStringNotContainsString(' or ', preg_replace('/^.*? where /', '', preg_replace('/ group by .*$/', '', $inner)), $case . ': nothing widens the range');
            $this->assertSame([self::firstDay(31), '2026-11-28'], $q->getBindings(), $case . ': the range is the only condition with dates');
            $this->assertDoesNotMatchRegularExpression('/date\(fj\.submission_time\)\s*(between|>|<|=)/', $sql, $case);
            $this->assertDoesNotMatchRegularExpression('/straight_join|force index|use index|\/\*\+/', $sql, $case);

            // The plan: from_jnts is read by the date range, once.
            if (DB::getDriverName() === 'mysql') {
                $plan = array_map(fn ($r) => (array) $r, DB::select('EXPLAIN ' . $q->toRawSql()));
                $fj = array_values(array_filter($plan, fn ($r) => ($r['table'] ?? '') === 'fj'))[0];
                $this->assertContains('idx_from_jnts_submission_time', explode(',', (string) $fj['possible_keys']), $case);
            } else {
                $plan = implode("\n", array_map(fn ($r) => (string) ((array) $r)['detail'], DB::select('EXPLAIN QUERY PLAN ' . $q->toRawSql())));
                $this->assertStringContainsString('SEARCH fj USING INDEX idx_from_jnts_submission_time (submission_time>? AND submission_time<?)', $plan, $case);
                $this->assertSame(1, preg_match_all('/(SEARCH|SCAN) fj\b/', $plan), $case . ': ' . $plan);
            }
        }
    }

    #[DataProviderExternal(SummaryDaysFixtureTest::class, 'plan')]
    public function test_S_332_2_4_the_item_summary_payload_is_the_fixture_byte_for_byte(string $name, ?string $scenario, int $minutes, string $role, array $query): void
    {
        $this->seedDataset();
        if ($scenario) $this->{$scenario}();
        if ($minutes) Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
        $res = $this->summary($role, $query + ['refresh' => 1])->assertOk();

        // Encoded as SummaryDaysFixtureTest wrote the file (a checkout may have given it Windows line ends).
        $this->assertSame(
            str_replace("\r\n", "\n", file_get_contents(self::fixturePath($name))),
            json_encode(self::normal($res->json()), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }
}
