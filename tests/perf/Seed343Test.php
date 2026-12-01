<?php

use App\Services\Chatbot\AdGroups;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 343: the throwaway SQLite file and made-up pages for browser343.mjs, which runs it (it isn't in a test suite). It
 * stops unless the database is its own file in storage/framework/testing/343.
 */
class Seed343Test extends ChatblastTestCase
{
    protected function setUp(): void
    {
        $file = str_replace('\\', '/', dirname(__DIR__, 2)) . '/storage/framework/testing/343/db.sqlite';
        if (getenv('DB_CONNECTION') !== 'sqlite' || str_replace('\\', '/', (string) getenv('DB_DATABASE')) !== $file || !is_file($file) || filesize($file) !== 0) {
            throw new RuntimeException('Refusing to run: only for its own new and empty SQLite file.');
        }
        parent::setUp();
        if (str_replace('\\', '/', (string) DB::connection()->getDatabaseName()) !== $file) throw new RuntimeException('Refusing to run: another database is open.');
    }

    public function test_seed(): void
    {
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php', 'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2025_07_15_232022_create_ads_manager_reports_table.php', 'database/migrations/2025_07_17_222429_add_headline_and_body_to_ads_manager_reports_table.php',
            'database/migrations/2025_07_17_224216_rename_body_to_body_ad_settings_in_ads_manager_reports_table.php']]);
        $this->user();
        $s = app(PageSettings::class);
        app(ChatbotFields::class)->add('Promo Text');
        $pages = [
            'Made-up Serum Shop' => ['price' => '499', 'quantity' => '2', 'item_name_in_jnt_dashboard' => 'Glow Serum', 'main_flow' => "Hello po!\nGlow Serum \u{1F600} Ñ", 'promo_text' => 'Buy 1 take 1'],
            'Made-up Soap Shop' => ['price' => '199', 'quantity' => '3', 'item_name_in_jnt_dashboard' => 'Rice Soap', 'main_flow' => 'Old text', 'seq_1' => 'Old follow-up', 'promo_text' => 'Old promo'],
            'Made-up Secret Shop' => ['price' => '299', 'main_flow' => 'Hi'],
        ];
        foreach (array_keys($pages) as $i => $page) {
            $this->page($page, (string) (1001 + $i));
            foreach ($pages[$page] as $k => $v) $s->set($page, 'chatbot', $k, $v);
        }
        // Windows line breaks: a browser changes them by itself, also in a field that nobody touched.
        $s->set('Made-up Secret Shop', 'chatbot', 'prompt_1', "made-up secret\r\ntext", true);
        $s->set('Made-up Secret Shop', 'chatbot', 'item_name_in_jnt_dashboard', 'Hidden Toner', true);
        $groups = app(AdGroups::class);
        $groups->setMode('Made-up Soap Shop', true);
        foreach ([['Summer ads', '111', ['price' => '149', 'main_flow' => 'Summer hello']], ['Payday ads', '222', ['quantity' => '5']]] as [$name, $ad, $values]) {
            $this->assertTrue($groups->save('Made-up Soap Shop', null, $name, [$ad], $values, 1)['ok']);
        }
        $this->assertCount(3, $s->pagesWith('botcake', ['page_id', 'token']));
    }
}
