<?php

namespace Tests\Feature\TeamFilter419;

use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/TeamFilter419TestCase.php';

/**
 * Spec 419 amendment 2: the Team filter on the macro orders screens (/encoder/checker_1, its download and AI checker
 * count, /encoder/summary, /encoder/page-name, /macro/orders) and order-encode final. Picking teams narrows to their
 * pages; never wider; "All teams" is today's result, switch on or off. The writes keep what the person may change.
 */
class OrderScreensTeamFilterTest extends TeamFilter419TestCase
{
    private int $i1;
    private int $i2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->order(self::L);
        $this->i1 = $this->order(self::I);
        $this->i2 = $this->order(self::I2);
    }

    /** @return list<int> the ids /encoder/checker_1 lists */
    private function checkerIds(User $user, string $query = ''): array
    {
        $r = $this->signedAs($user)->get('/encoder/checker_1' . ($query === '' ? '?' : $query . '&') . 'date=2026-12-10')->assertOk();

        return collect($r->viewData('records')->items())->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    }

    public function test_checker_1_narrows_to_the_picked_teams(): void
    {
        $both = [$this->i1, $this->i2];
        // Switch off, All teams: as before; a pick narrows.
        foreach ([$this->staff, $this->manager, $this->ceo] as $u) $this->assertSame($both, $this->checkerIds($u));
        $this->assertSame([$this->i2], $this->checkerIds($this->staff, self::teams(self::B)));

        $this->switchOn();
        $this->assertSame($both, $this->checkerIds($this->manager));
        $this->assertSame([$this->i1], $this->checkerIds($this->manager, self::teams(self::A)));
        $r = $this->signedAs($this->manager)->get('/encoder/checker_1' . self::teams(self::B) . '&date=2026-12-10')->assertOk();
        $this->assertSame([self::I2], $r->viewData('pages')->all());
        $this->assertSame(1, $r->viewData('statusCounts')['TOTAL']);
        $this->assertStringContainsString('data-team-filter', (string) $r->getContent());
        $this->assertSame($both, $this->checkerIds($this->ceo, self::teams(self::A, self::B)));
        // Never wider.
        $this->assertSame([$this->i1], $this->checkerIds($this->staff, self::teams(self::B)));
        $this->assertSame([], $this->checkerIds($this->oic, self::teams(self::A)));
        $this->assertSame($both, $this->checkerIds($this->ceo, self::teams('forged')));
        // Team A's staff gets no filter (one team).
        $this->assertStringNotContainsString('data-team-filter', (string) $this->signedAs($this->staff)->get('/encoder/checker_1?date=2026-12-10')->getContent());
    }

    public function test_the_ai_checker_count_follows_the_grid(): void
    {
        DB::table('macro_output')->update(['STATUS' => null, 'all_user_input' => 'hi', 'PROVINCE' => null]);
        $count = fn (User $u, array $h = []) => $this->signedAs($u)->getJson('/encoder/checker_1/ai-checker/count?date=2026-12-10', $h)->assertOk()->json('count');
        $this->switchOn();
        $this->assertSame(2, $count($this->ceo));
        $this->assertSame(1, $count($this->ceo, self::header(self::B)));
        $this->assertSame(1, $count($this->staff, self::header(self::B)));
    }

    public function test_writes_keep_the_persons_pages_not_the_pick(): void
    {
        $this->switchOn();
        // A write on a page of the person's other team still saves while a team is picked (the pick narrows lists only).
        $this->signedAs($this->manager)->post('/encoder/checker_1/update-field' . self::teams(self::A), ['id' => $this->i2, 'field' => 'COD', 'value' => '321'])->assertOk();
        $this->assertSame('321', $this->row($this->i2)->COD);
        // And a pick never opens another team's write.
        $this->signedAs($this->staff)->post('/encoder/checker_1/update-field' . self::teams(self::B), ['id' => $this->i2, 'field' => 'COD', 'value' => '9'])->assertNotFound();
        $this->assertSame('321', $this->row($this->i2)->COD);
    }

    public function test_summary_page_name_and_macro_orders_narrow_to_the_picked_teams(): void
    {
        $summaryPages = fn (User $u, string $q = '?') => array_keys($this->signedAs($u)->get('/encoder/summary' . $q . '&start_date=2026-12-10&end_date=2026-12-10')->assertOk()->viewData('summary')['2026-12-10'] ?? []);
        $pageNames = fn (User $u, string $q = '?') => $this->signedAs($u)->get('/encoder/page-name' . $q . '&date=2026-12-10')->assertOk()->viewData('rows')->pluck('PAGE')->all();
        $this->switchOn();
        $this->assertSame([self::I, self::I2], $summaryPages($this->manager));
        $this->assertSame([self::I2], $summaryPages($this->manager, self::teams(self::B)));
        $this->assertSame([self::I], $summaryPages($this->staff, self::teams(self::B)));
        $this->assertSame([self::I, self::I2], $pageNames($this->ceo));
        $this->assertSame([self::I], $pageNames($this->ceo, self::teams(self::A)));
        $this->assertSame([], $pageNames($this->oic, self::teams(self::A)));

        $this->mysqlFunctions();
        $perItem = fn (User $u, string $q = '?') => $this->signedAs($u)->get('/macro/orders' . $q . '&date_range=2026-12-10+to+2026-12-10&q=&by=name')->assertOk()->viewData('grandTotal');
        $pending = fn (User $u, string $q = '?') => (int) ($this->signedAs($u)->get('/encoder/pending-rate' . $q . '&start_date=2026-12-10&end_date=2026-12-10')->assertOk()->viewData('data')->first()?->total ?? 0);
        $this->assertSame(2, $perItem($this->ceo));
        $this->assertSame(1, $perItem($this->ceo, self::teams(self::B)));
        $this->assertSame(1, $perItem($this->staff, self::teams(self::B)));
        $this->assertSame(2, $pending($this->manager));
        $this->assertSame(1, $pending($this->manager, self::teams(self::A)));
        $this->assertStringContainsString('data-team-filter', (string) $this->signedAs($this->ceo)->get('/macro/orders?date_range=2026-12-10+to+2026-12-10')->getContent());
    }

    public function test_order_encode_final_narrows_to_the_picked_teams(): void
    {
        $now = now();
        foreach ([self::L, self::I, self::I2] as $page) {
            DB::table('order_encodes')->insert(['page' => $page, 'spreadsheet_id' => 's', 'tab' => 't', 'mode' => 'import', 'status' => 'done',
                'input' => '{}', 'macro_output_id' => $this->order($page), 'created_at' => $now, 'updated_at' => $now]);
        }
        $pages = fn (User $u, string $q = '?') => $this->signedAs($u)->get('/order-encode/final' . $q . '&from=2020-01-01')->assertOk()->viewData('pages')->all();
        $this->assertEqualsCanonicalizing([self::I, self::I2], $pages($this->manager));
        $this->assertSame([self::I2], $pages($this->manager, self::teams(self::B)));
        $this->switchOn();
        $this->assertEqualsCanonicalizing([self::I, self::I2], $pages($this->manager));
        $this->assertSame([self::I], $pages($this->manager, self::teams(self::A)));
        $this->assertSame([self::I], $pages($this->staff, self::teams(self::B)));
        $this->assertEqualsCanonicalizing([self::I, self::I2], $pages($this->ceo, self::teams('forged')));
    }
}
