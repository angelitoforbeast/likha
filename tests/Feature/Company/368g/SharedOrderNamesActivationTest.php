<?php

namespace Tests\Feature\Company\S368g;

require_once dirname(__DIR__) . '/368d/C/SliceCTestCase.php';

use App\Support\Company;
use App\Support\CompanyOwnTags;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368dC\SliceCTestCase;

/**
 * Spec 368g G3 and G4. A page name (PAGE) used by orders of two companies: other tables (ads, Botcake chats, RTS) still
 * key on page name, so a silent mix is worse than a refusal.
 *  - G3: company:activate refuses while a page name is used by orders of the activating company and of another company,
 *    and lists those names with the order count per company.
 *  - G4: company:tag-own --from-id never tags a page name that another company's orders use (also before the id it
 *    starts from); it lists such names and skips them.
 * The server's company is likha; incepxion's rows moved in (spec 372) but it is not active.
 */
class SharedOrderNamesActivationTest extends SliceCTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CompanyOwnTags::$pauseMs = 0;
        // Written as the data move writes it (no model guard: incepxion is not active).
        DB::table('page_settings')->insert(['page_name' => 'Shop I', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'incepxion',
            'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();
    }

    protected function tearDown(): void
    {
        CompanyOwnTags::$pauseMs = 200;
        parent::tearDown();
    }

    private function order(string $page, ?string $co = null): int
    {
        $id = $this->macro($page);
        if ($co !== null) $this->stamp($id, $co);

        return $id;
    }

    private function artisan_(string $command, array $args = []): array
    {
        $code = Artisan::call($command, $args);
        Company::flush();

        return [$code, Artisan::output()];
    }

    public function test_g3_activation_refuses_while_a_page_name_is_used_by_both_companies_orders(): void
    {
        $this->order('Shop L');
        $this->order('TELE 1');
        $this->order('tele 1 ');       // the same name, another spelling
        $this->order('TELE 1', 'incepxion');
        $this->order('Shop I', 'incepxion');
        $this->order('FF', 'incepxion'); // only incepxion's orders use it: not shared

        [$code] = $this->artisan_('company:tag-own');
        $this->assertSame(0, $code);
        $this->assertNull(Company::tagOf('TELE 1'), 'tag-own leaves a name another company uses untagged');

        [$code, $out] = $this->artisan_('company:activate', ['company' => 'incepxion']);
        $this->assertSame(1, $code, $out);
        $this->assertFalse(Company::isActive('incepxion'));
        $this->assertStringContainsString('incepxion was not activated: 1 page name(s) are used by orders of incepxion and of another company', $out);
        $this->assertMatchesRegularExpression('/TELE 1: likha 2, incepxion 1/', $out);
        $this->assertStringNotContainsString('FF', $out);
        $this->assertStringNotContainsString('Shop I', $out);

        // Once the names are sorted out (here: incepxion's order renamed, then tag-own again), it activates.
        DB::table('macro_output')->where('PAGE', 'TELE 1')->whereIn('id', DB::table('macro_output_pages')->where('host_scope', 'incepxion')->pluck('macro_output_id'))->update(['PAGE' => 'TELE I1']);
        $this->artisan_('company:tag-own'); // TELE 1 is now only likha's: tagged
        [$code, $out] = $this->artisan_('company:activate', ['company' => 'incepxion']);
        $this->assertSame(0, $code, $out);
        $this->assertTrue(Company::isActive('incepxion'));
    }

    public function test_g4_tag_own_from_id_skips_and_lists_a_name_another_company_s_earlier_order_uses(): void
    {
        $first = $this->order('TELE 1', 'incepxion'); // before the id the run starts after
        $this->order('TELE 1');
        $this->order('MANUAL 2');

        [$code, $out] = $this->artisan_('company:tag-own', ['--from-id' => $first]);
        $this->assertSame(0, $code, $out);
        $this->assertNull(Company::tagOf('TELE 1'), $out);
        $this->assertSame('likha', Company::tagOf('MANUAL 2'));
        $this->assertStringContainsString("Skipped 1 order page name(s) that another company's orders use: TELE 1", $out);

        // The dry run lists them too.
        [, $out] = $this->artisan_('company:tag-own', ['--dry-run' => true, '--from-id' => $first]);
        $this->assertStringContainsString("Skipped 1 order page name(s) that another company's orders use: TELE 1", $out);
    }

    public function test_g4_a_full_run_lists_the_skipped_names_too(): void
    {
        $this->order('TELE 1', 'incepxion');
        $this->order('TELE 1');

        [, $out] = $this->artisan_('company:tag-own');
        $this->assertNull(Company::tagOf('TELE 1'));
        $this->assertStringContainsString("Skipped 1 order page name(s) that another company's orders use: TELE 1", $out);
    }
}
