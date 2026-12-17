<?php

namespace Tests\Feature\Scope419;

use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/Scope419TestCase.php';

/**
 * Spec 419: the macro orders screens (/encoder/checker_1 and its actions, /encoder/summary, /encoder/page-name, the AI
 * checker, /macro/orders, /encoder/pending-rate) keep to the team's pages while the switch is on; switch off: as before.
 */
class MacroOrdersTeamScopeTest extends Scope419TestCase
{
    private int $l;
    private int $i1;
    private int $i2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->l = $this->order(self::L);
        $this->i1 = $this->order(self::I);
        $this->i2 = $this->order(self::I2);
    }

    /** @return list<int> the ids /encoder/checker_1 lists to $user */
    private function checkerIds(User $user): array
    {
        $r = $this->signedAs($user)->get('/encoder/checker_1?date=2026-12-10')->assertOk();

        return collect($r->viewData('records')->items())->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    }

    public function test_checker_1_lists_the_teams_orders_only_while_the_switch_is_on(): void
    {
        $both = [$this->i1, $this->i2];
        // Switch off: everyone of the company sees both pages, as before.
        foreach ([$this->staff, $this->oic, $this->ceo] as $u) $this->assertSame($both, $this->checkerIds($u));

        $this->switchOn();
        $this->assertSame([$this->i1], $this->checkerIds($this->staff));
        $r = $this->signedAs($this->staff)->get('/encoder/checker_1?date=2026-12-10')->assertOk();
        $this->assertSame([self::I], $r->viewData('pages')->all());
        $this->assertSame(1, $r->viewData('statusCounts')['TOTAL']);
        // The page filter cannot reach another page.
        $r = $this->signedAs($this->staff)->get('/encoder/checker_1?date=2026-12-10&PAGE=' . urlencode(self::I2))->assertOk();
        $this->assertCount(0, $r->viewData('records'));
        // Not placed: none. CEO: every page.
        $this->assertSame([], $this->checkerIds($this->oic));
        $this->assertSame($both, $this->checkerIds($this->ceo));
    }

    public function test_writes_on_another_pages_orders_are_refused_while_the_switch_is_on(): void
    {
        // Switch off: the staff edits Shop I2's order, as before.
        $this->signedAs($this->staff)->post('/encoder/checker_1/update-field', ['id' => $this->i2, 'field' => 'COD', 'value' => '111'])->assertOk();
        $this->assertSame('111', $this->row($this->i2)->COD);

        $this->switchOn();
        $this->signedAs($this->staff)->post('/encoder/checker_1/update-field', ['id' => $this->i2, 'field' => 'COD', 'value' => '222'])->assertNotFound();
        $this->signedAs($this->staff)->post('/encoder/checker_1/update', ['records' => [$this->i2 => ['COD' => '222']]])->assertNotFound();
        $this->signedAs($this->staff)->post('/encoder/checker_1/update', ['records' => [$this->i1 => ['COD' => '222'], $this->i2 => ['COD' => '222']]])->assertNotFound();
        $this->assertSame('111', $this->row($this->i2)->COD);
        $this->assertSame('998', $this->row($this->i1)->COD);
        // Nor can a team order move to another page.
        $this->signedAs($this->staff)->post('/encoder/checker_1/update-field', ['id' => $this->i1, 'field' => 'PAGE', 'value' => self::I2])->assertNotFound();
        $this->signedAs($this->staff)->post('/encoder/checker_1/update', ['records' => [$this->i1 => ['PAGE' => self::I2]]])->assertNotFound();
        $this->assertSame(self::I, $this->row($this->i1)->PAGE);
        // Its own team's order still saves.
        $this->signedAs($this->staff)->post('/encoder/checker_1/update-field', ['id' => $this->i1, 'field' => 'COD', 'value' => '500'])->assertOk();
        $this->signedAs($this->staff)->post('/encoder/checker_1/update', ['records' => [$this->i1 => ['COD' => '501']]])->assertRedirect();
        $this->assertSame('501', $this->row($this->i1)->COD);
        // Not placed: nothing; the CEO: every page.
        $this->signedAs($this->oic)->post('/encoder/checker_1/update-field', ['id' => $this->i1, 'field' => 'COD', 'value' => '9'])->assertNotFound();
        $this->signedAs($this->ceo)->post('/encoder/checker_1/update-field', ['id' => $this->i2, 'field' => 'COD', 'value' => '333'])->assertOk();
        $this->assertSame('333', $this->row($this->i2)->COD);
    }

    public function test_edit_and_update_refuse_another_pages_order_while_the_switch_is_on(): void
    {
        // edit() and update() have no route today, and edit's view is gone: past the checks, edit() fails on the view.
        $c = app(\App\Http\Controllers\MacroOutputController::class);
        $passes = function (callable $call): void {
            try {
                $call();
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('macro_output.edit', $e->getMessage());
            }
        };
        $this->signedAs($this->staff);
        $passes(fn () => $c->edit($this->i2)); // switch off: as before
        $this->switchOn();
        $this->assertNotFoundFrom(fn () => $c->edit($this->i2));
        $this->assertNotFoundFrom(fn () => $c->update(\Illuminate\Http\Request::create('/', 'PUT', ['FULL NAME' => 'X', 'PHONE NUMBER' => '1', 'ADDRESS' => 'A', 'PROVINCE' => 'P', 'CITY' => 'C', 'BARANGAY' => 'B']), $this->i2));
        $this->assertSame('Ana Shop I2', $this->row($this->i2)->{'FULL NAME'});
        $passes(fn () => $c->edit($this->i1));
    }

    public function test_validate_buttons_skip_another_pages_orders_while_the_switch_is_on(): void
    {
        // Switch off: both pages, as before.
        $res = $this->signedAs($this->staff)->postJson('/macro_output/validate-items', ['ids' => [$this->i1, $this->i2]])->assertOk()->json();
        $this->assertEqualsCanonicalizing([$this->i1, $this->i2], array_column($res, 'id'));
        DB::table('macro_output')->update(['item_checker' => null, 'validate_2' => null, 'validate_1' => null]);

        $this->switchOn();
        $res = $this->signedAs($this->staff)->postJson('/macro_output/validate-items', ['ids' => [$this->i1, $this->i2, $this->l]])->assertOk()->json();
        $this->assertSame([$this->i1], array_column($res, 'id'));
        $this->assertNull($this->row($this->i2)->item_checker);

        $res = $this->signedAs($this->staff)->postJson('/macro_output/validate', ['ids' => [$this->i1, $this->i2]])->assertOk()->json();
        $this->assertSame([$this->i1], array_column($res, 'id'));
        $this->assertNull($this->row($this->i2)->validate_2);

        $this->signedAs($this->staff)->post('/macro_output/validate1', ['date' => '2026-12-10'])->assertOk();
        $this->assertSame(1, (int) $this->row($this->i1)->validate_1);
        $this->assertNull($this->row($this->i2)->validate_1);

        $this->assertSame(1, $this->signedAs($this->staff)->getJson('/macro_output/validated-summary?date=2026-12-10')->json('total_rows'));
        $this->assertSame(0, $this->signedAs($this->oic)->getJson('/macro_output/validated-summary?date=2026-12-10')->json('total_rows'));
        $this->assertSame(2, $this->signedAs($this->ceo)->getJson('/macro_output/validated-summary?date=2026-12-10')->json('total_rows'));
    }

    public function test_validated_summary_is_unchanged_while_the_switch_is_off(): void
    {
        foreach ([$this->staff, $this->oic, $this->ceo] as $u) {
            $this->assertSame(2, $this->signedAs($u)->getJson('/macro_output/validated-summary?date=2026-12-10')->json('total_rows'));
        }
    }

    public function test_summary_and_page_name_follow_the_team(): void
    {
        $summaryPages = fn (User $u) => array_keys($this->signedAs($u)->get('/encoder/summary?start_date=2026-12-10&end_date=2026-12-10')->assertOk()->viewData('summary')['2026-12-10'] ?? []);
        $pageNames = fn (User $u) => $this->signedAs($u)->get('/encoder/page-name?date=2026-12-10')->assertOk()->viewData('rows')->pluck('PAGE')->all();

        foreach ([$this->staff, $this->oic, $this->ceo] as $u) {
            $this->assertSame([self::I, self::I2], $summaryPages($u));
            $this->assertSame([self::I, self::I2], $pageNames($u));
        }
        $this->switchOn();
        $this->assertSame([self::I], $summaryPages($this->staff));
        $this->assertSame([self::I], $pageNames($this->staff));
        $this->assertSame(1, $this->signedAs($this->staff)->get('/encoder/summary?start_date=2026-12-10&end_date=2026-12-10')->viewData('totalCounts')['TOTAL']);
        $this->assertSame([], $summaryPages($this->oic));
        $this->assertSame([], $pageNames($this->oic));
        $this->assertSame([self::I, self::I2], $summaryPages($this->ceo));
        $this->assertSame([self::I, self::I2], $pageNames($this->ceo));
    }

    public function test_download_holds_the_teams_orders_only_while_the_switch_is_on(): void
    {
        $this->mysqlFunctions();
        $csv = fn (User $u) => $this->signedAs($u)->get('/macro_output/download?date=2026-12-10')->getContent();
        $off = $csv($this->staff);
        $this->assertStringContainsString('ANA SHOP I2', $off);
        $this->assertStringContainsString('"ANA SHOP I",', $off);

        $this->switchOn();
        $on = $csv($this->staff);
        $this->assertStringContainsString('"ANA SHOP I",', $on);
        $this->assertStringNotContainsString('ANA SHOP I2', $on);
        // Another page by name: nothing to download.
        $this->signedAs($this->staff)->get('/macro_output/download?date=2026-12-10&PAGE=' . urlencode(self::I2))->assertRedirect()->assertSessionHas('error');
        $this->assertStringContainsString('ANA SHOP I2', $csv($this->ceo));
    }

    public function test_pancake_chat_of_another_pages_order_is_not_found_while_the_switch_is_on(): void
    {
        foreach ([self::I, self::I2] as $page) {
            DB::table('pancake_conversations')->insert(['pancake_page_id' => 'p-' . $page, 'full_name' => 'Ana FB ' . $page, 'customers_chat' => 'Chat ' . $page]);
        }
        $more = fn (User $u, array $body) => $this->signedAs($u)->postJson('/macro_output/pancake-more', $body)->assertOk();
        $more($this->staff, ['id' => $this->i2])->assertJson(['found' => true, 'text' => 'Chat Shop I2']);
        $more($this->staff, ['fb_name' => 'Ana FB Shop I2'])->assertJson(['found' => true]);

        $this->switchOn();
        $more($this->staff, ['id' => $this->i1])->assertJson(['found' => true, 'text' => 'Chat Shop I']);
        $more($this->staff, ['id' => $this->i2])->assertJson(['found' => false]);
        $more($this->staff, ['fb_name' => 'Ana FB Shop I2'])->assertJson(['found' => false]);
        $more($this->oic, ['id' => $this->i1])->assertJson(['found' => false]);
        $more($this->ceo, ['id' => $this->i2])->assertJson(['found' => true]);
        $more($this->ceo, ['fb_name' => 'Ana FB Shop I2'])->assertJson(['found' => true]);
    }

    public function test_ai_checker_keeps_to_the_team_while_the_switch_is_on(): void
    {
        // Incomplete rows (chat, no status, a blank field): the AI checker's set.
        DB::table('macro_output')->whereIn('id', [$this->i1, $this->i2])->update(['STATUS' => '', 'all_user_input' => 'Hi', 'BARANGAY' => '']);
        $count = fn (User $u) => $this->signedAs($u)->getJson('/encoder/checker_1/ai-checker/count?date=2026-12-10')->assertOk()->json('count');
        foreach ([$this->staff, $this->oic, $this->ceo] as $u) $this->assertSame(2, $count($u));
        $this->signedAs($this->staff)->getJson("/encoder/checker_1/ai-checker/row-state/{$this->i2}")->assertOk();
        $this->assertSame([$this->i1, $this->i2], $this->signedAs($this->staff)->postJson('/encoder/checker_1/ai-checker/start', ['ids' => [$this->i1, $this->i2]])->json('ids'));

        $this->switchOn();
        $this->assertSame(1, $count($this->staff));
        $this->assertSame(0, $count($this->oic));
        $this->assertSame(2, $count($this->ceo));
        $this->assertSame([$this->i1], $this->signedAs($this->staff)->postJson('/encoder/checker_1/ai-checker/start', ['date' => '2026-12-10'])->json('ids'));
        $this->assertSame([$this->i1], $this->signedAs($this->staff)->postJson('/encoder/checker_1/ai-checker/start', ['ids' => [$this->i1, $this->i2]])->json('ids'));
        $this->signedAs($this->staff)->postJson('/encoder/checker_1/ai-checker/start', ['ids' => [$this->i2]])->assertStatus(422);
        $this->signedAs($this->staff)->getJson("/encoder/checker_1/ai-checker/row-state/{$this->i1}")->assertOk();
        $this->signedAs($this->staff)->getJson("/encoder/checker_1/ai-checker/row-state/{$this->i2}")->assertNotFound();
        $this->signedAs($this->staff)->postJson("/encoder/checker_1/ai-checker/run-row/{$this->i2}")->assertNotFound()->assertJson(['ok' => false]);
        $this->signedAs($this->oic)->postJson("/encoder/checker_1/ai-checker/run-row/{$this->i1}")->assertNotFound();
        $this->signedAs($this->ceo)->getJson("/encoder/checker_1/ai-checker/row-state/{$this->i2}")->assertOk();
    }

    public function test_ai_checker_logs_keep_to_the_team_while_the_switch_is_on(): void
    {
        $log = fn (string $page, ?string $batch) => DB::table('ai_checker_logs')->insert(['user_name' => 'U', 'source' => $batch ? 'batch' : 'single',
            'batch_id' => $batch, 'page' => $page, 'outcome' => 'fixed', 'duration_ms' => 100, 'created_at' => now(), 'updated_at' => now()]);
        $log(self::I, 'b-i');
        $log(self::I2, 'b-i2');
        $log(self::I, 'b-mixed');
        $log(self::I2, 'b-mixed');
        $log(self::I, null);
        $log(self::I2, null);
        $logs = function (User $u) {
            $r = $this->signedAs($u)->get('/encoder/checker_1/ai-checker/logs')->assertOk();

            return [$r->viewData('batches')->pluck('batch_id')->sort()->values()->all(), $r->viewData('singles')->pluck('page')->sort()->values()->all()];
        };
        $all = [['b-i', 'b-i2', 'b-mixed'], [self::I, self::I2]];
        $this->assertSame($all, $logs($this->staff));

        $this->switchOn();
        $this->assertSame([['b-i'], [self::I]], $logs($this->staff));
        $this->assertSame([[], []], $logs($this->oic));
        $this->assertSame($all, $logs($this->ceo));
    }

    public function test_orders_per_item_and_pending_rate_follow_the_team(): void
    {
        $this->mysqlFunctions();
        DB::table('macro_output')->where('id', $this->i2)->update(['STATUS' => 'Cannot Proceed']);
        $pending = fn (User $u) => (int) ($this->signedAs($u)->get('/encoder/pending-rate?start_date=2026-12-10&end_date=2026-12-10')->assertOk()->viewData('data')->first()?->total ?? 0);
        $perItem = fn (User $u) => $this->signedAs($u)->get('/macro/orders?date_range=2026-12-10+to+2026-12-10&q=&by=name')->assertOk()->viewData('grandTotal');

        $off = [$pending($this->staff), $perItem($this->staff)];
        $this->assertSame(2, $off[0]);
        $this->assertSame([$pending($this->ceo), $perItem($this->ceo)], $off);
        $this->assertSame($off, [$pending($this->oic), $perItem($this->oic)]);

        $this->switchOn();
        $this->assertSame(1, $pending($this->staff));
        $this->assertSame(0, $pending($this->oic));
        $this->assertSame(2, $pending($this->ceo));
        $this->assertLessThan($perItem($this->ceo), $perItem($this->staff));
        $this->assertSame($off[1], $perItem($this->ceo));
    }
}
