<?php

namespace Tests\Feature\Company\Slice368bB;

require_once __DIR__ . '/SliceBTestCase.php';

use Illuminate\Support\Facades\DB;

/** Spec 368b slice B: the checker 1 screen (/encoder/checker_1) and its actions keep to the user's company. */
class MacroOutputScreensTest extends SliceBTestCase
{
    private int $l;
    private int $i;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
        $this->l = $this->order(self::L);
        $this->i = $this->order(self::I);
    }

    public function test_S_368b_1_checker_1_lists_and_pages_only_the_users_company(): void
    {
        $res = $this->actingAs($this->userOf('likha'))->get('/encoder/checker_1?date=2026-12-10');
        $res->assertOk();
        $ids = collect($res->viewData('records')->items())->pluck('id')->all();
        $this->assertSame([$this->l], $ids);
        $this->assertSame([self::L], $res->viewData('pages')->all());
        $this->assertSame(1, $res->viewData('statusCounts')['TOTAL']);

        $res = $this->actingAs($this->userOf('incepxion'))->get('/encoder/checker_1?date=2026-12-10');
        $this->assertSame([$this->i], collect($res->viewData('records')->items())->pluck('id')->all());
        $this->assertSame([self::I], $res->viewData('pages')->all());
    }

    public function test_S_368b_1_summary_and_validated_summary_count_only_the_users_company(): void
    {
        $this->order(self::I);
        $res = $this->actingAs($this->userOf('likha'))->get('/encoder/summary?start_date=2026-12-10&end_date=2026-12-10');
        $res->assertOk();
        $this->assertSame(1, $res->viewData('totalCounts')['TOTAL']);
        $this->assertSame([self::L], array_keys($res->viewData('summary')['2026-12-10']));

        $json = $this->actingAs($this->userOf('incepxion'))->getJson('/macro_output/validated-summary?date=2026-12-10')->json();
        $this->assertSame(2, $json['total_rows']);
    }

    public function test_S_368b_1_download_holds_only_the_users_company(): void
    {
        // download_all (Marketing - OIC): the check before it uses MySQL's CHAR_LENGTH.
        $res = $this->actingAs($this->userOf('likha', 'Marketing - OIC'))->get('/macro_output/download?date=2026-12-10&download_all=1');
        $res->assertOk();
        $csv = $res->getContent();
        $this->assertStringContainsString('ANA SHOP L', $csv);
        $this->assertStringNotContainsString('ANA SHOP I', $csv);
    }

    public function test_S_368b_2_another_companys_row_cannot_be_opened_or_changed(): void
    {
        $user = $this->userOf('likha');
        $this->actingAs($user);
        // edit() and update() have no route today; called directly they still refuse the row.
        $c = app(\App\Http\Controllers\MacroOutputController::class);
        $this->assertNotFoundFrom(fn () => $c->edit($this->i));
        $this->assertNotFoundFrom(fn () => $c->update(\Illuminate\Http\Request::create('/', 'PUT', ['FULL NAME' => 'X', 'PHONE NUMBER' => '1', 'ADDRESS' => 'A', 'PROVINCE' => 'P', 'CITY' => 'C', 'BARANGAY' => 'B']), $this->i));
        $this->actingAs($user)->post('/encoder/checker_1/update-field', ['id' => $this->i, 'field' => 'COD', 'value' => '1'])->assertNotFound();
        $this->actingAs($user)->post('/encoder/checker_1/update', ['records' => [$this->i => ['COD' => '1']]])->assertNotFound();
        $this->assertSame('998', $this->row($this->i)->COD);

        $this->actingAs($user)->postJson('/macro_output/pancake-more', ['id' => $this->i])->assertOk()->assertJson(['found' => false]);

        // Its own row still works.
        $this->actingAs($user)->post('/encoder/checker_1/update-field', ['id' => $this->l, 'field' => 'COD', 'value' => '500'])->assertOk();
        $this->assertSame('500', $this->row($this->l)->COD);
    }

    public function test_S_368b_2_a_row_cannot_be_moved_to_another_companys_page(): void
    {
        $user = $this->userOf('likha');
        $this->actingAs($user)->post('/encoder/checker_1/update-field', ['id' => $this->l, 'field' => 'PAGE', 'value' => self::I])->assertNotFound();
        $this->actingAs($user)->post('/encoder/checker_1/update', ['records' => [$this->l => ['PAGE' => self::I]]])->assertNotFound();
        $this->assertSame(self::L, $this->row($this->l)->PAGE);
    }

    public function test_S_368b_2_validate_buttons_skip_another_companys_ids(): void
    {
        $user = $this->userOf('likha');
        $res = $this->actingAs($user)->postJson('/macro_output/validate-items', ['ids' => [$this->l, $this->i]])->assertOk()->json();
        $this->assertSame([$this->l], array_column($res, 'id'));
        $this->assertNull($this->row($this->i)->item_checker);

        $res = $this->actingAs($user)->postJson('/macro_output/validate', ['ids' => [$this->l, $this->i]])->assertOk()->json();
        $this->assertSame([$this->l], array_column($res, 'id'));
        $this->assertNull($this->row($this->i)->validate_2);

        $this->actingAs($user)->post('/macro_output/validate1', ['date' => '2026-12-10']);
        $this->assertSame(1, (int) $this->row($this->l)->validate_1);
        $this->assertNull($this->row($this->i)->validate_1);
    }

    public function test_S_368b_4_one_company_lists_every_row_with_the_same_sql(): void
    {
        DB::table('page_settings')->where('provider', 'site')->delete();
        \Tests\Feature\Company\ActiveCompanies::onlyDefault(); // spec 368c D6: one active company
        \App\Support\Company::flush();
        $res = $this->actingAs($this->userOf('likha'))->get('/encoder/checker_1?date=2026-12-10');
        $this->assertEqualsCanonicalizing([$this->l, $this->i], collect($res->viewData('records')->items())->pluck('id')->all());
    }
}
