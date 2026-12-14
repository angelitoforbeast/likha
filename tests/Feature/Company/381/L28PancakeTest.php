<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/SweepPeopleTestCase.php';

/**
 * Spec 381 L28 (high: customer names and PSIDs): the Pancake screens show only the conversations of the viewer's
 * company's pages (a conversation's page is its Pancake page id's pancake_id row). Pancake ids with no mapping are the
 * server's default company's (spec 368b, as Company::scope keeps rows with no page).
 */
class L28PancakeTest extends SweepPeopleTestCase
{
    private function seedPancake(): void
    {
        $this->twoCompaniesWithStaff();
        foreach (['P-L' => 'Shop L', 'P-I' => 'Shop I'] as $id => $page) {
            DB::table('pancake_id')->insert(['pancake_page_id' => $id, 'pancake_page_name' => $page, 'created_at' => now(), 'updated_at' => now()]);
        }
        $at = now('Asia/Manila')->subDay()->setTime(10, 0)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        foreach (['P-L' => 'Buyer Lorna', 'P-I' => 'Buyer Ingrid', 'P-X' => 'Buyer Xena'] as $id => $name) {
            DB::table('pancake_conversations')->insert(['pancake_page_id' => $id, 'full_name' => $name, 'psid' => 'psid-' . $id,
                'customers_chat' => 'hello', 'created_at' => $at, 'updated_at' => $at]);
        }
    }

    public function test_S_381_1_L28_pancake_conversations_are_the_viewers_company(): void
    {
        $this->seedPancake();
        $bad = [];
        // likha (the server's company) also keeps the unmapped page id's conversation (P-X).
        foreach (['likha' => [['Buyer Lorna', 'Buyer Xena'], ['Buyer Ingrid']], 'incepxion' => [['Buyer Ingrid'], ['Buyer Lorna', 'Buyer Xena']]] as $co => [$own, $other]) {
            $this->signIn($co);
            foreach (['/pancake/index', '/pancake/retrieve2'] as $url) {
                $html = $this->get($url)->assertOk()->getContent();
                foreach ($own as $n) if (!str_contains($html, $n)) $bad[] = "{$co} {$url}: {$n} missing";
                foreach ($other as $n) if (str_contains($html, $n)) $bad[] = "{$co} {$url}: shows {$n}";
            }
            // The exact page filter on the other company's page shows nothing.
            $html = $this->get('/pancake/index?pancake_page_name=' . urlencode($co === 'likha' ? 'Shop I' : 'Shop L'))->assertOk()->getContent();
            foreach ($other as $n) if (str_contains($html, $n)) $bad[] = "{$co} /pancake/index page filter: shows {$n}";
            $map = $this->get('/pancake/page-id-mapping')->assertOk();
            $ids = collect($map->viewData('mappings'))->pluck('pancake_page_id')->all();
            if ($ids !== [$co === 'likha' ? 'P-L' : 'P-I']) $bad[] = "{$co} page-id-mapping: " . implode(', ', $ids);
            $unmapped = collect($map->viewData('unmapped'))->pluck('pancake_page_id')->all();
            if ($unmapped !== ($co === 'likha' ? ['P-X'] : [])) $bad[] = "{$co} unmapped: " . implode(', ', $unmapped);
        }
        $this->assertSame([], $bad);
    }

    public function test_S_381_3_L28_one_company_lists_every_conversation(): void
    {
        $this->pageOf('Shop L', 'likha');
        DB::table('pancake_id')->insert(['pancake_page_id' => 'P-L', 'pancake_page_name' => 'Shop L', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['P-L' => 'Buyer Lorna', 'P-X' => 'Buyer Xena'] as $id => $name) {
            DB::table('pancake_conversations')->insert(['pancake_page_id' => $id, 'full_name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->signIn('likha');
        DB::enableQueryLog();
        $this->get('/pancake/index')->assertOk()->assertSee('Buyer Lorna')->assertSee('Buyer Xena');
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        $this->assertStringNotContainsString('"pancake_page_id" in (select', $sql, 'one company: no clause');
    }
}
