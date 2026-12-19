<?php

namespace Tests\Feature\PageSettings;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\DefaultFlows;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Botcake\BotcakeApiTestCase;

/**
 * Amendment 441-4, the sheet import path (page-settings:import-botcake --apply): a page the sheet brings for the first
 * time is linked to the default flow of its type in use; a page that existed before (it had rows, even inactive) is not.
 */
class ImportBotcakeDefaultFlow441Test extends BotcakeApiTestCase
{
    private const SHEET = 'TESTSETTINGS441';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php', 'database/migrations/2026_11_12_100000_add_source_to_page_settings.php']]);
        $this->sheet->ranges[self::SHEET . "|'BOTCAKE API'!A2:D"] = [
            ['Page Nueva', 'tok-nueva-secret-1111', '1001', '7001'],
            ['Page Vieja', 'tok-vieja-secret-2222', '1002', '7002'],
        ];
        // Page Vieja was on the server before (removed: its row is inactive).
        $s = app(PageSettings::class);
        $s->set('Page Vieja', 'botcake', 'page_id', '1002');
        foreach ($s->pageQuery('Page Vieja')->get() as $row) $s->deactivate($row);
    }

    public function test_441_4_the_sheet_import_links_a_new_page_to_the_default_and_leaves_an_existing_one(): void
    {
        $flow = ChatbotFlow::create(['name' => 'Orders default', 'graph' => ['nodes' => [['id' => 'n1', 'type' => 'start', 'x' => 0, 'y' => 0, 'config' => []]], 'edges' => []]]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        $this->assertNull(DefaultFlows::save('orders', $flow->id, now('Asia/Manila')->toDateString(), null));

        // A dry run writes nothing, links nothing.
        Artisan::call('page-settings:import-botcake', ['spreadsheetId' => self::SHEET]);
        $this->assertNull(app(PageSettings::class)->get('Page Nueva', 'chatbot', 'flow_id'));

        $this->assertSame(0, Artisan::call('page-settings:import-botcake', ['spreadsheetId' => self::SHEET, '--apply' => true]));
        $this->assertStringContainsString('Page Nueva | new page: default flow "Orders default" linked', Artisan::output());
        $s = app(PageSettings::class);
        $this->assertSame((string) $flow->id, $s->get('Page Nueva', 'chatbot', 'flow_id'));
        $this->assertSame('default flow (orders)', $s->pageQuery('Page Nueva')->where('key', 'flow_id')->where('active', true)->value('source'));
        $this->assertNull($s->get('Page Vieja', 'chatbot', 'flow_id'), 'a page that existed before is not linked');
        $this->assertSame('1002', $s->get('Page Vieja', 'botcake', 'page_id'));
    }
}
