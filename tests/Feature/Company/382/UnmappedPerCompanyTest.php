<?php

namespace Tests\Feature\Company\S382;

use App\Models\User;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/PancakeAutoMapTestCase.php';
require_once __DIR__ . '/../368b/A/TwoCompanies.php';

/**
 * Spec 382 S-382.B: the Unmapped list of the Pancake ID Mapping page shows each company its own unmapped page ids (the
 * company of the id's single catalog name, else of its page id); an id of no known company shows to the default company
 * only. The server's default company here is likha (TwoCompanies): Shop L likha (page id 1001), Shop I incepxion (2001).
 */
class UnmappedPerCompanyTest extends PancakeAutoMapTestCase
{
    use \Tests\Feature\Company\S368b\A\TwoCompanies;

    private function signIn(string $co, string $email): User
    {
        $user = $this->user('CEO', $email);
        $this->userOf((int) $user->id, $co);
        $this->actingAs($user);

        return $user;
    }

    /** @return list<string> the unmapped ids the signed-in user's page lists, sorted */
    private function unmappedIds(): array
    {
        $view = $this->get('/pancake/page-id-mapping')->assertOk();

        return collect($view->viewData('unmapped'))->pluck('pancake_page_id')->map(fn ($v) => (string) $v)->sort()->values()->all();
    }

    private function seedTwoCompanies(): void
    {
        $this->twoCompanies();
        $this->pageOf('Shop I2', 'incepxion');
        $this->pageIdOf('Shop I2', '5111');
        $this->mapPage('Shop L', '5001');                // mapped: never in the Unmapped list

        $this->ad('5101', 'shop l');                     // catalog name of a likha page (already mapped to 5001)
        $this->ad('5102', 'Shop I', 1_000_000_001);      // catalog name of an incepxion page; a moved catalog row
        $this->ad('5111', 'Name X');                     // two catalog names: decided by its page id (Shop I2)
        $this->ad('5111', 'Name Y');
        $this->ad('5112', 'Nameless Page');              // a name with no company and no page id: no company
        foreach (['5001', '5101', '5102', '1001', '2001', '5109', '5111', '5112'] as $id) {
            DB::table('pancake_conversations')->insert(['pancake_page_id' => $id, 'full_name' => 'Buyer ' . $id,
                'customers_chat' => '0917 123 4567', 'created_at' => now(), 'updated_at' => now()]);
        }
        // A moved conversation row (id from 1e9) of an incepxion page id: its row id never decides its company.
        DB::table('pancake_conversations')->insert(['id' => 1_000_000_050, 'pancake_page_id' => '2001', 'full_name' => 'Moved Buyer',
            'customers_chat' => '0917 123 4567', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_S_382_B_1_a_likha_user_sees_likhas_unmapped_ids_and_not_incepxions(): void
    {
        $this->seedTwoCompanies();
        $this->signIn('likha', 'l@example.test');

        // likha is the default company here, so it also lists the ids of no company (5109, 5112).
        $this->assertSame(['1001', '5101', '5109', '5112'], $this->unmappedIds());
    }

    public function test_S_382_B_2_an_incepxion_user_sees_incepxions_and_not_likhas(): void
    {
        $this->seedTwoCompanies();
        $this->signIn('incepxion', 'i@example.test');

        $this->assertSame(['2001', '5102', '5111'], $this->unmappedIds());
    }

    public function test_S_382_B_3_an_id_of_unknown_company_shows_to_the_default_company_only(): void
    {
        $this->seedTwoCompanies();
        $this->assertTrue(Company::isDefault('likha'));
        $unknown = ['5109', '5112'];

        $this->signIn('likha', 'l@example.test');
        $this->assertSame($unknown, array_values(array_intersect($this->unmappedIds(), $unknown)));

        $this->signIn('incepxion', 'i@example.test');
        $this->assertSame([], array_values(array_intersect($this->unmappedIds(), $unknown)));
    }

    public function test_S_382_B_4_store_update_and_delete_of_another_companys_page_are_still_404(): void
    {
        $this->seedTwoCompanies();
        $l = DB::table('pancake_id')->where('pancake_page_name', 'Shop L')->value('id');

        $this->signIn('incepxion', 'i@example.test');
        $this->put('/pancake/page-id-mapping/' . $l, ['pancake_page_id' => '5001', 'pancake_page_name' => 'Shop L'])->assertNotFound();
        $this->delete('/pancake/page-id-mapping/' . $l)->assertNotFound();
        $this->post('/pancake/page-id-mapping', ['pancake_page_id' => '5101', 'pancake_page_name' => 'Shop L2'])->assertNotFound();
        $this->pageOf('Shop L2', 'likha');
        $this->post('/pancake/page-id-mapping', ['pancake_page_id' => '5101', 'pancake_page_name' => 'Shop L2'])->assertNotFound();
        $this->assertSame(['5001' => 'Shop L'], $this->mappings());

        // Its own page still saves.
        $this->post('/pancake/page-id-mapping', ['pancake_page_id' => '5102', 'pancake_page_name' => 'Shop I'])->assertRedirect();
        $this->assertSame(['5001' => 'Shop L', '5102' => 'Shop I'], $this->mappings());
    }

    public function test_S_382_B_5_with_one_company_the_page_behaves_as_before(): void
    {
        $this->mapPage('Shop L', '5001');
        $this->ad('5101', 'Shop X');
        foreach (['5001', '5101', '5109'] as $id) {
            DB::table('pancake_conversations')->insert(['pancake_page_id' => $id, 'full_name' => 'Buyer ' . $id,
                'customers_chat' => '0917 123 4567', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->actingAs($this->user());
        $this->assertTrue(Company::single());

        DB::enableQueryLog();
        $this->assertSame(['5101', '5109'], $this->unmappedIds());
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('ad_catalog', $sql, 'one company: no catalog read, the list as before');
    }
}
