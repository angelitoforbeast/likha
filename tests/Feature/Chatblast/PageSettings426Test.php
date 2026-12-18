<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\ChatbotConnections;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\PageSettingsScreen;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 426: the Page settings "Bot type" column and filter read Botcake or IncepxionBot, never Forbeast. A gateway page
 * is IncepxionBot whichever gateway (forbeast or incepxionbot) carries it; the stored values and "Replies via" stay.
 * The bot's Page settings list (S-426.3) shows this same API answer (it passes the site's answer through).
 */
class PageSettings426Test extends ChatblastTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake();
        // Both gateways set up on this site (no call is made: Http is faked).
        config(['services.gateway.url' => 'https://gw.example.test', 'services.gateway.key' => 'test-key-426',
            'services.incepxionbot.url' => 'https://bot.example.test', 'services.incepxionbot.key' => 'test-key-426b']);
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php', 'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php']]);
        $s = app(PageSettings::class);
        foreach ([['Page Cake', '1001'], ['Page Fb', '2002'], ['Page Ib', '3003']] as [$p, $id]) $this->page($p, $id);
        $s->set('Page Fb', 'chatbot', 'provider', 'gateway', false, null, true);
        $s->set('Page Fb', 'chatbot', 'gateway', 'forbeast', false, null, true);
        $s->set('Page Ib', 'chatbot', 'provider', 'gateway', false, null, true);
        $s->set('Page Ib', 'chatbot', 'gateway', 'incepxionbot', false, null, true);
    }

    private function list(array $query = []): array
    {
        return $this->getJson('/chatbot/pages-api/list' . ($query ? '?' . http_build_query($query) : ''))->assertOk()->json();
    }

    private function names(array $data): array
    {
        $n = array_column($data['pages'], 'page');
        sort($n);

        return $n;
    }

    public function test_426_1_bot_type_is_incepxionbot_on_either_gateway_and_botcake_for_botcake_pages(): void
    {
        $this->actingAs($this->user());
        $data = $this->list();
        $type = array_column($data['pages'], 'bot_type', 'page');
        ksort($type);
        $this->assertSame(['Page Cake' => 'Botcake', 'Page Fb' => 'IncepxionBot', 'Page Ib' => 'IncepxionBot'], $type);
        // The editor header says the same.
        $this->assertSame('IncepxionBot', $this->getJson('/chatbot/pages-api/page?page=2002')->assertOk()->json('page.bot_type'));
        $this->assertSame('IncepxionBot', $this->getJson('/chatbot/pages-api/page?page=3003')->assertOk()->json('page.bot_type'));
        $this->assertSame('Botcake', $this->getJson('/chatbot/pages-api/page?page=1001')->assertOk()->json('page.bot_type'));
        $this->assertStringNotContainsString('Forbeast', json_encode([array_column($data['pages'], 'bot_type'), $data['facets']['type']]));
    }

    public function test_426_2_the_filter_offers_exactly_botcake_and_incepxionbot_and_incepxionbot_lists_both_gateways(): void
    {
        $this->actingAs($this->user());
        $this->assertSame(['Botcake', 'IncepxionBot'], $this->list()['facets']['type']);
        $this->assertSame(['Page Fb', 'Page Ib'], $this->names($this->list(['f_type' => 'IncepxionBot'])));
        $this->assertSame(['Page Cake'], $this->names($this->list(['f_type' => 'Botcake'])));
        $this->assertSame(['Page Cake', 'Page Fb', 'Page Ib'], $this->names($this->list(['f_type' => 'Botcake,IncepxionBot'])));
        // An address saved before 426 (Forbeast / Incepxionbot) reads as IncepxionBot.
        $old = $this->list(['f_type' => 'Forbeast,Incepxionbot']);
        $this->assertSame(['type' => ['IncepxionBot']], $old['filters']);
        $this->assertSame(['Page Fb', 'Page Ib'], $this->names($old));
    }

    public function test_426_2_the_filter_offers_both_choices_even_when_no_page_uses_one(): void
    {
        $this->assertSame(['Botcake', 'IncepxionBot'], PageSettingsScreen::facets([])['type']);
        $this->assertSame(['Botcake', 'IncepxionBot'], PageSettingsScreen::facets([['bot_type' => 'Botcake']])['type']);
    }

    public function test_426_4_internal_values_and_replies_via_are_unchanged(): void
    {
        $this->actingAs($this->user());
        $rows = collect($this->list()['pages'])->keyBy('page');
        // Replies via (the bulk bar, the editor's Replies via card) still names the gateway that answers.
        $this->assertSame('Forbeast', $rows['Page Fb']['replies_via']);
        $this->assertSame('Incepxionbot', $rows['Page Ib']['replies_via']);
        $this->assertSame('Botcake', $rows['Page Cake']['replies_via']);
        // Stored settings and the shared labels Health / Speed / Replies compare against.
        $s = app(PageSettings::class);
        $this->assertSame('forbeast', $s->get('Page Fb', 'chatbot', 'gateway'));
        $this->assertSame('incepxionbot', $s->get('Page Ib', 'chatbot', 'gateway'));
        $this->assertSame(['forbeast' => 'Forbeast', 'incepxionbot' => 'Incepxionbot'], Gateways::LABELS);
        $this->assertSame(['Botcake', 'Forbeast'], ChatbotConnections::BOTS);
        $this->assertSame('forbeast', Gateways::active('Page Fb'));
        $this->assertSame('incepxionbot', Gateways::active('Page Ib'));
    }
}
