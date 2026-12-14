<?php

namespace Tests\Feature\Company\S381;

use App\Models\PageSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L9: the Page Settings grid (/chatblast/page-settings/grid), its poll (?since=) and /customer-counts list only
 * the viewer's company's pages, setting values, sync plans and customer counts. Shop L is likha, Shop I incepxion.
 */
class L9PageSettingsGridTest extends JntCompanyTestCase
{
    private function seedBoth(): void
    {
        foreach (['Shop L' => 'likha-value', 'Shop I' => 'incepxion-value'] as $page => $value) {
            PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'chat.key', 'value' => $value, 'active' => true]);
            DB::table('botcake_psid_import_runs')->insert(['status' => 'done', 'source' => 'api', 'page_name' => $page,
                'created_at' => now(), 'updated_at' => now()]);
            foreach ([1, 2] as $n) {
                DB::table('botcake_psids')->insert(['source' => 'api', 'status' => 'available', 'fb_name' => 'Buyer', 'page' => $page,
                    'psid' => $page . $n, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table('botcake_psids')->insert(['source' => 'api', 'status' => 'available', 'fb_name' => 'Buyer', 'page' => 'Shop I',
            'psid' => 'Shop I3', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<int, string> the page keys of the grid rows */
    private function gridKeys(): array
    {
        return array_column($this->getJson('/chatblast/page-settings/grid')->assertOk()->json('rows'), 'key');
    }

    public function test_S_381_1_L9_grid_lists_only_the_viewers_pages_and_values(): void
    {
        $this->twoCompanies();
        $this->seedBoth();

        $this->signIn('likha');
        $l = $this->getJson('/chatblast/page-settings/grid')->assertOk();
        $this->assertContains('shop l', array_column($l->json('rows'), 'key'));
        $this->assertNotContains('shop i', array_column($l->json('rows'), 'key'));
        $this->assertStringNotContainsString('incepxion-value', $l->getContent());

        $this->signIn('incepxion');
        $i = $this->gridKeys();
        $this->assertContains('shop i', $i);
        $this->assertNotContains('shop l', $i);
    }

    public function test_S_381_1_L9_grid_poll_sends_only_the_viewers_changes_and_sync_plans(): void
    {
        $this->twoCompanies();
        $since = now()->subMinute()->format('Y-m-d H:i:s');
        $this->seedBoth();

        $this->signIn('likha');
        $r = $this->getJson('/chatblast/page-settings/grid?since=' . urlencode($since))->assertOk();
        $this->assertSame(['shop l'], array_values(array_unique(array_column($r->json('cells'), 'page'))));
        $this->assertSame([], array_values(array_diff(array_keys((array) $r->json('info')), ['shop l'])));
        $this->assertStringNotContainsString('incepxion-value', $r->getContent());
        $this->assertStringNotContainsString('shop i', $r->getContent());
    }

    public function test_S_381_1_L9_customer_counts_are_the_viewers_own_per_company_cache(): void
    {
        $this->twoCompanies();
        $this->seedBoth();

        $this->signIn('likha');
        $this->assertSame(['shop l' => 2], $this->getJson('/chatblast/page-settings/customer-counts')->assertOk()->json('counts'));
        $this->signIn('incepxion');
        $this->assertSame(['shop i' => 3], $this->getJson('/chatblast/page-settings/customer-counts')->assertOk()->json('counts'));
        $this->signIn('likha');
        $this->assertSame(['shop l' => 2], $this->getJson('/chatblast/page-settings/customer-counts')->assertOk()->json('counts'));
    }

    public function test_S_381_3_L9_one_company_grid_and_counts_are_unchanged(): void
    {
        $this->pageOf('Shop L', 'likha');
        foreach (['Shop L', 'Shop X'] as $page) {
            PageSetting::create(['page_name' => $page, 'provider' => 'botcake', 'key' => 'chat.key', 'value' => 'v', 'active' => true]);
            DB::table('botcake_psids')->insert(['source' => 'api', 'status' => 'available', 'fb_name' => 'Buyer', 'page' => $page, 'psid' => $page,
                'created_at' => now(), 'updated_at' => now()]);
        }
        $this->signIn('likha');
        $keys = $this->gridKeys();
        $this->assertContains('shop l', $keys);
        $this->assertContains('shop x', $keys);
        $this->assertSame(['shop l' => 1, 'shop x' => 1], $this->getJson('/chatblast/page-settings/customer-counts')->assertOk()->json('counts'));
    }
}
