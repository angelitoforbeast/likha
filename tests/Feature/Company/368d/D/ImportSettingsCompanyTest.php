<?php

namespace Tests\Feature\Company\Slice368dD;

require_once __DIR__ . '/SliceDTestCase.php';

use App\Models\JntChatblastGsheetSetting;
use Illuminate\Support\Facades\DB;

/**
 * Spec 368d slice D, item 2: the import settings (Checker2 sheet, Botcake PSID sheet, J&T chatblast sheet, conversation
 * tracker, cancel detector) are per company: a user lists, changes and deletes only the settings of their company, and a
 * new setting gets the user's company.
 */
class ImportSettingsCompanyTest extends SliceDTestCase
{
    private const URL = 'https://docs.google.com/spreadsheets/d/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    /** [likha's setting id, incepxion's setting id] of $table. */
    private function settings(string $table, array $values): array
    {
        return [$this->rowOf($table, 'likha', $values), $this->rowOf($table, 'incepxion', $values)];
    }

    public function test_368d_D2_checker2_sheet_settings_are_per_company(): void
    {
        [$l, $i] = $this->settings('checker_2_settings', ['gsheet_name' => 'C2', 'sheet_url' => self::URL . 'C2/edit', 'sheet_range' => 'A:D']);
        $user = $this->userOf('incepxion');

        $res = $this->actingAs($user)->get('/checker_2/gsheet/settings')->assertOk();
        $this->assertSame([$i], $res->viewData('settings')->pluck('id')->all());
        $res = $this->actingAs($user)->get('/checker_2/gsheet/import')->assertOk();
        $this->assertSame([$i], $res->viewData('settings')->pluck('id')->all());

        $this->actingAs($user)->put("/checker_2/gsheet/settings/{$l}", ['sheet_url' => self::URL . 'X/edit', 'sheet_range' => 'A:B'])->assertNotFound();
        $this->actingAs($user)->delete("/checker_2/gsheet/settings/{$l}")->assertNotFound();
        $this->assertSame(self::URL . 'C2/edit', DB::table('checker_2_settings')->where('id', $l)->value('sheet_url'));

        $this->actingAs($user)->delete("/checker_2/gsheet/settings/{$i}")->assertRedirect();
        $this->assertSame([$l], DB::table('checker_2_settings')->pluck('id')->all());
    }

    public function test_368d_D2_botcake_psid_sheet_settings_are_per_company(): void
    {
        [$l, $i] = $this->settings('botcake_psid_settings', ['gsheet_name' => 'PSID', 'sheet_url' => self::URL . 'P1/edit', 'sheet_range' => 'PSID!A:J']);
        $user = $this->userOf('incepxion');

        $res = $this->actingAs($user)->get('/botcake/psid/settings')->assertOk();
        $this->assertSame([$i], $res->viewData('settings')->pluck('id')->all());
        $res = $this->actingAs($user)->get('/botcake/psid/import')->assertOk();
        $this->assertSame([$i], $res->viewData('settings')->pluck('id')->all());

        // 404 before any call to Google.
        $this->actingAs($user)->post("/botcake/psid/settings/{$l}", ['sheet_url' => self::URL . 'X/edit', 'sheet_range' => 'A:B'])->assertNotFound();
        $this->actingAs($user)->delete("/botcake/psid/settings/{$l}")->assertNotFound();
        $this->assertSame(2, DB::table('botcake_psid_settings')->count());

        $this->actingAs($user)->delete("/botcake/psid/settings/{$i}")->assertRedirect();
        $this->assertSame([$l], DB::table('botcake_psid_settings')->pluck('id')->all());
    }

    public function test_368d_D2_jnt_chatblast_sheet_settings_and_the_export_use_the_companys_own_latest_setting(): void
    {
        [$l, $i] = $this->settings('jnt_chatblast_gsheet_settings', ['gsheet_name' => 'Export', 'sheet_url' => self::URL . 'J1/edit', 'sheet_range' => 'Export!A:K']);
        $l2 = $this->rowOf('jnt_chatblast_gsheet_settings', 'likha', ['gsheet_name' => 'Export 2', 'sheet_url' => self::URL . 'J2/edit', 'sheet_range' => 'Export!A:K']);
        $user = $this->userOf('incepxion');

        $res = $this->actingAs($user)->get('/jnt/chatblast/gsheet/settings')->assertOk();
        $this->assertSame([$i], $res->viewData('settings')->pluck('id')->all());
        $this->assertSame($i, $res->viewData('active')->id);

        // "Active = latest": each company's own latest (ExportJntStatusToGsheet reads it the same way).
        $this->assertSame($i, $this->as('incepxion', fn () => JntChatblastGsheetSetting::latest('id')->first()->id));
        $this->assertSame($l2, $this->as('likha', fn () => JntChatblastGsheetSetting::latest('id')->first()->id));

        $this->actingAs($user)->delete("/jnt/chatblast/gsheet/settings/{$l}")->assertNotFound();
        $this->assertSame(3, DB::table('jnt_chatblast_gsheet_settings')->count());
    }

    public function test_368d_D2_conversation_tracker_settings_are_per_company(): void
    {
        [$l, $i] = $this->settings('conversation_tracker_settings', ['sheet_url' => self::URL . 'T1/edit', 'sheet_id' => 'T1', 'selected_sheet_name' => 'Tab']);
        $user = $this->userOf('incepxion');

        $res = $this->actingAs($user)->get('/conversation/tracker/settings')->assertOk();
        $this->assertSame([$i], $res->viewData('settings')->pluck('id')->all());

        $this->actingAs($user)->put("/conversation/tracker/settings/{$l}", ['sheet_url' => self::URL . 'X/edit', 'selected_sheet_name' => 'X'])->assertNotFound();
        $this->actingAs($user)->delete("/conversation/tracker/settings/{$l}")->assertNotFound();
        $this->assertSame('Tab', DB::table('conversation_tracker_settings')->where('id', $l)->value('selected_sheet_name'));

        $this->actingAs($user)->delete("/conversation/tracker/settings/{$i}")->assertRedirect();
        $this->assertSame([$l], DB::table('conversation_tracker_settings')->pluck('id')->all());
    }

    public function test_368d_D2_cancel_detector_settings_are_per_company(): void
    {
        [$l, $i] = $this->settings('cancel_detector_settings', ['sheet_url' => self::URL . 'D1/edit', 'sheet_id' => 'D1', 'selected_sheet_name' => 'Tab']);
        $user = $this->userOf('incepxion');

        $res = $this->actingAs($user)->get('/conversation/cancel-detector/settings')->assertOk();
        $this->assertSame([$i], $res->viewData('settings')->pluck('id')->all());

        $this->actingAs($user)->put("/conversation/cancel-detector/settings/{$l}", ['sheet_url' => self::URL . 'X/edit', 'selected_sheet_name' => 'X'])->assertNotFound();
        $this->actingAs($user)->post("/conversation/cancel-detector/settings/{$l}/toggle-archive")->assertNotFound();
        $this->actingAs($user)->delete("/conversation/cancel-detector/settings/{$l}")->assertNotFound();
        $this->assertSame([0, 'Tab'], [(int) DB::table('cancel_detector_settings')->where('id', $l)->value('is_archived'), DB::table('cancel_detector_settings')->where('id', $l)->value('selected_sheet_name')]);

        $this->actingAs($user)->post("/conversation/cancel-detector/settings/{$i}/toggle-archive")->assertRedirect();
        $this->assertSame(1, (int) DB::table('cancel_detector_settings')->where('id', $i)->value('is_archived'));
    }

    public function test_368d_D2_a_new_setting_gets_the_users_company(): void
    {
        $this->actingAs($this->userOf('incepxion'))->post('/checker_2/gsheet/settings', ['sheet_url' => self::URL . 'N1/edit', 'sheet_range' => 'A:D'])->assertRedirect();
        $this->actingAs($this->userOf('incepxion'))->post('/jnt/chatblast/gsheet/settings', ['sheet_url' => self::URL . 'N2/edit', 'sheet_range' => 'Export!A:K'])->assertRedirect();
        $this->actingAs($this->userOf('incepxion'))->post('/conversation/tracker/settings', ['sheet_url' => self::URL . 'N3/edit', 'selected_sheet_name' => 'Tab'])->assertRedirect();
        $this->actingAs($this->userOf('incepxion'))->post('/conversation/cancel-detector/settings', ['sheet_url' => self::URL . 'N4/edit', 'selected_sheet_name' => 'Tab'])->assertRedirect();
        $this->actingAs($this->userOf('likha'))->post('/conversation/cancel-detector/settings', ['sheet_url' => self::URL . 'N5/edit', 'selected_sheet_name' => 'Tab'])->assertRedirect();

        foreach (['checker_2_settings', 'jnt_chatblast_gsheet_settings', 'conversation_tracker_settings'] as $t) {
            $this->assertSame(['incepxion'], DB::table($t)->pluck('host_scope')->all(), $t);
        }
        $this->assertSame(['incepxion', null], DB::table('cancel_detector_settings')->orderBy('id')->pluck('host_scope')->all());
    }
}
