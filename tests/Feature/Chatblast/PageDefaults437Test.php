<?php

namespace Tests\Feature\Chatblast;

use App\Models\ChatbotFlow;
use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\ChatbotPageCheck;
use App\Services\Chatbot\PageDefaults;
use App\Services\Chatbot\PageGenerate;
use App\Services\Chatbot\PageGenerateAi;
use App\Services\Chatbot\PageValues;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Spec 437, the page side: a default of the page's type fills only a field the page has no value for, wherever the
 * page's values are read (the replies' botfields, the editor, the gateway values API, Generate, the Check); a page's own
 * value always wins and no page row is ever written. Page Uno is an Orders page (the company is Orders), Page Dos an
 * Appointments page. The day is fixed: 2026-12-20 10:00 Manila.
 */
class PageDefaults437Test extends ChatblastTestCase
{
    private const DAY = '2026-12-20';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php', 'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php']]);
        $this->travelTo(Carbon::parse(self::DAY . ' 10:00:00', 'Asia/Manila'));
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '2002');
        $s = app(PageSettings::class);
        $s->set('Page Uno', 'chatbot', 'main_flow', 'Own main flow ng Uno');
        $s->set('Page Uno', 'chatbot', 'after_order_1', 'Salamat sa order!');
        $s->set('Page Dos', 'chatbot', 'page_type', 'appointments');
        $s->set('Page Dos', 'chatbot', 'after_order_1', 'Salamat sa booking!');
    }

    private function def(string $type, string $field, string $value, string $from = self::DAY): void
    {
        $this->assertNull(PageDefaults::save($type, $field, $value, $from, 7), $type . '.' . $field);
    }

    private function standardDefaults(): void
    {
        $this->def('orders', 'main_flow', 'Default main flow');
        $this->def('orders', 'fill_up_form', 'Default order form');
        $this->def('orders', 'seq_1', 'Default follow-up 1');
        $this->def('orders', 'seq_img_1', 'https://img.example/default-1.png');
        $this->def('orders', 'after_order_1', 'Default after order');
        $this->def('appointments', 'fill_up_form', 'Default booking form');
        $this->def('appointments', 'after_order_1', 'Default after booking');
    }

    private function bot(string $page): array
    {
        return app(ChatbotPage::class)->botfields($page);
    }

    private function editor(string $ref): array
    {
        return collect($this->getJson('/chatbot/pages-api/page?page=' . $ref)->assertOk()->json('fields'))->keyBy('key')->all();
    }

    /** Every page_settings row of the pages (all but the defaults' own rows), as stored. */
    private function pageRows(): array
    {
        return DB::table('page_settings')->where('provider', '!=', PageDefaults::PROVIDER)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_437_3_an_empty_field_takes_the_default_of_its_type_wherever_it_is_read(): void
    {
        $this->standardDefaults();

        // Replies (botfields: flows, sequences, comments): by key and by column label.
        $uno = $this->bot('Page Uno');
        $this->assertSame('Own main flow ng Uno', $uno['main_flow'], 'the page\'s own value wins');
        $this->assertSame('Default order form', $uno['fill_up_form']);
        $this->assertSame('Default order form', $uno['Fill-Up Form']);
        $this->assertSame(['Default follow-up 1', 'https://img.example/default-1.png'], [$uno['seq_1'], $uno['seq_img_1']]);
        $this->assertSame('Salamat sa order!', $uno['after_order_1']);
        $dos = $this->bot('Page Dos');
        $this->assertSame('Default booking form', $dos['fill_up_form'], 'an Appointments page takes the Appointments defaults');
        $this->assertArrayNotHasKey('main_flow', $dos, 'never a default of the other type');
        $this->assertSame('Salamat sa booking!', $dos['after_order_1']);
        // The version of a default is its own row (Results).
        $this->assertSame(PageDefaults::inUse('orders')['fill_up_form']['id'], ChatbotPage::versionIds('Page Uno')[\App\Services\Chatbot\ChatbotVars::norm('fill_up_form')]['id']);

        // The gateway values API: value stays the page's own; source and the default say what the page uses.
        $read = collect(app(PageValues::class)->read('Page Uno'))->keyBy('key');
        $this->assertSame(['Own main flow ng Uno', 'own', 'Default main flow'], [$read['main_flow']['value'], $read['main_flow']['source'], $read['main_flow']['default_value']]);
        $this->assertSame([null, 'default', 'Default order form', self::DAY], [$read['fill_up_form']['value'], $read['fill_up_form']['source'], $read['fill_up_form']['default_value'], $read['fill_up_form']['default_since']]);
        $this->assertSame(['empty', null], [$read['loop_3_form']['source'], $read['loop_3_form']['default_value']]);

        // Generate: the steps in use (the default follow-up 1) and the value it replaces.
        $this->actingAs($this->user());
        $this->assertSame(1, app(PageGenerate::class)->plan('Page Uno', null)['steps']);
        $this->app->instance(PageGenerateAi::class, new class extends PageGenerateAi {
            public function __construct()
            {
            }

            public function choice(string $page): array
            {
                return ['openai', 'gpt-4.1-mini'];
            }

            public function ask(string $page, string $system, string $user): array
            {
                return ['provider' => 'openai', 'model' => 'gpt-4.1-mini', 'tokens_in' => 10, 'tokens_out' => 10, 'ok' => true,
                    'answer' => ['texts' => ['fill_up_form' => 'Generated form'], 'images' => []]];
            }
        });
        $run = app(PageGenerate::class)->run('Page Uno', ['product_name' => 'Kape'], ['fill_up_form']);
        $form = collect($run['fields'])->firstWhere('key', 'fill_up_form');
        $this->assertSame(['Default order form', 'Generated form'], [$form['was'], $form['new']]);

        // The Check: a field a default fills is not missing.
        $flow = ChatbotFlow::forceCreate(['name' => 'Flow 437', 'graph' => ['nodes' => [['id' => 'n1', 'type' => 'message', 'config' => ['text' => '{{Fill-Up Form}} {{Loop 3 Form}}']]], 'edges' => []], 'published_at' => now()]);
        app(PageSettings::class)->set('Page Uno', 'chatbot', 'flow_id', (string) $flow->id, false, null, true);
        $reasons = implode(' | ', app(ChatbotPageCheck::class)->check('Page Uno', true)['reasons']);
        $this->assertStringContainsString('Missing: Loop 3 Form', $reasons);
        $this->assertStringNotContainsString('Fill-Up Form', $reasons);
    }

    public function test_437_4_a_page_keeps_its_own_values_and_no_page_row_changes(): void
    {
        $before = $this->pageRows();
        $this->standardDefaults();
        $this->def('orders', 'main_flow', 'Default main flow, saved again');
        $this->def('orders', 'main_flow', 'Scheduled main flow', '2026-12-28');
        $this->def('orders', 'loop_3_form', 'Default loop 3');
        $this->assertNull(PageDefaults::remove('orders', 'loop_3_form', self::DAY, 7));
        $this->assertNull(PageDefaults::remove('orders', 'main_flow', '2026-12-28', 7));
        $this->bot('Page Uno');
        $this->bot('Page Dos');
        $this->actingAs($this->user());
        $this->editor('1001');
        app(PageValues::class)->read('Page Uno');
        $this->assertEquals($before, $this->pageRows(), 'saving, scheduling, replacing and removing defaults and reading pages write no page row');

        // Copy values and From another page give the page's own values only.
        $this->assertSame('', $this->getJson('/chatbot/pages-api/values?page=1001')->assertOk()->json('values.fill_up_form'));
        $row = $this->getJson('/chatbot/pages-api/row?page=1001')->assertOk()->json();
        $this->assertStringNotContainsString('Default order form', $row['text']);

        // The generic page settings routes neither show nor change the defaults' rows.
        $id = PageDefaults::inUse('orders')['fill_up_form']['id'];
        $this->post('/chatblast/page-settings/' . $id . '/deactivate')->assertNotFound();
        $this->getJson('/chatblast/page-settings/history?page_name=_all&provider=page_default&key=orders.fill_up_form.20261220')->assertNotFound();
        $this->getJson('/chatblast/page-settings/history?page_name=_all&provider=chatbot&key=ai_provider')->assertOk(); // the route itself answers
        $this->assertSame('Default order form', PageDefaults::inUse('orders')['fill_up_form']['value']);
        $this->assertSame('Own main flow ng Uno', $this->bot('Page Uno')['main_flow']);
    }

    public function test_437_5_a_scheduled_default_starts_at_00_00_manila_of_its_date(): void
    {
        $this->def('orders', 'fill_up_form', 'Form v1');
        $this->def('orders', 'fill_up_form', 'Form v2', '2026-12-22');
        $this->assertSame('Form v1', $this->bot('Page Uno')['fill_up_form']);
        $this->assertSame(['2026-12-22'], array_column(PageDefaults::scheduled('orders')['fill_up_form'], 'from'));

        $this->travelTo(Carbon::parse('2026-12-21 23:59:59', 'Asia/Manila'));
        $this->assertSame('Form v1', $this->bot('Page Uno')['fill_up_form']);
        $this->travelTo(Carbon::parse('2026-12-22 00:00:00', 'Asia/Manila'));
        $this->assertSame('Form v2', $this->bot('Page Uno')['fill_up_form']);
        $this->assertSame('2026-12-22', PageDefaults::inUse('orders')['fill_up_form']['since']);
        $this->assertSame(['in_use', 'earlier'], array_column(PageDefaults::history('orders', 'fill_up_form'), 'state'));
        $this->assertSame('Effective from: today or a later date.', PageDefaults::save('orders', 'fill_up_form', 'Late', '2026-12-21', 7));
    }

    public function test_437_6_a_type_change_switches_which_defaults_fill_the_page(): void
    {
        $this->standardDefaults();
        $this->actingAs($this->user());
        $this->assertSame('Default order form', $this->bot('Page Uno')['fill_up_form']);
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'appointments'])->assertOk();
        $uno = $this->bot('Page Uno');
        $this->assertSame('Default booking form', $uno['fill_up_form']);
        $this->assertSame('Own main flow ng Uno', $uno['main_flow']);
        $this->assertArrayNotHasKey('seq_1', $uno, 'no Orders default on an Appointments page');
        $this->assertSame('default', $this->editor('1001')['fill_up_form']['source']);
        $this->assertSame('Default booking form', $this->editor('1001')['fill_up_form']['default']);
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => [], 'page_type' => 'orders'])->assertOk();
        $this->assertSame('Default order form', $this->bot('Page Uno')['fill_up_form']);
    }

    public function test_437_7_the_editor_says_what_each_field_uses_and_a_save_makes_it_the_pages_own(): void
    {
        $this->standardDefaults();
        $this->actingAs($this->user());
        $f = $this->editor('1001');
        $this->assertSame(['Own main flow ng Uno', 'own', 'Default main flow', self::DAY], [$f['main_flow']['value'], $f['main_flow']['source'], $f['main_flow']['default'], $f['main_flow']['default_since']]);
        $this->assertSame(['', 'default', 'Default order form', self::DAY], [$f['fill_up_form']['value'], $f['fill_up_form']['source'], $f['fill_up_form']['default'], $f['fill_up_form']['default_since']]);
        $this->assertSame(['', 'empty', null, null], [$f['loop_3_form']['value'], $f['loop_3_form']['source'], $f['loop_3_form']['default'], $f['loop_3_form']['default_since']]);

        // A normal page save: the page's own value from now on.
        $r = $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => ['fill_up_form' => ['value' => 'Own form ng Uno', 'was' => '']]])->assertOk()->json();
        $this->assertSame(1, $r['saved']);
        $after = collect($r['editor']['fields'])->keyBy('key');
        $this->assertSame(['Own form ng Uno', 'own', 'Default order form'], [$after['fill_up_form']['value'], $after['fill_up_form']['source'], $after['fill_up_form']['default']]);
        $this->assertSame('Own form ng Uno', $this->bot('Page Uno')['fill_up_form']);
        $this->assertSame('Default order form', PageDefaults::inUse('orders')['fill_up_form']['value'], 'the default is unchanged');
        // Clearing it: the default again.
        $this->postJson('/chatbot/pages-api/save', ['page' => '1001', 'changes' => ['fill_up_form' => ['value' => '', 'was' => 'Own form ng Uno']]])->assertOk();
        $this->assertSame('Default order form', $this->bot('Page Uno')['fill_up_form']);
    }

    public function test_437_8_removing_a_default_or_none_set_leaves_the_field_empty_as_today(): void
    {
        $this->actingAs($this->user());
        $none = $this->bot('Page Uno');
        $this->assertArrayNotHasKey('fill_up_form', $none);
        $this->assertSame('empty', $this->editor('1001')['fill_up_form']['source']);

        $this->def('orders', 'fill_up_form', 'Default order form');
        $this->def('orders', 'fill_up_form', 'Next form', '2026-12-25');
        $this->assertSame('Default order form', $this->bot('Page Uno')['fill_up_form']);
        $this->assertNull(PageDefaults::remove('orders', 'fill_up_form', self::DAY, 7));
        $this->assertArrayNotHasKey('fill_up_form', $this->bot('Page Uno'));
        $this->assertSame(['empty', null], [$this->editor('1001')['fill_up_form']['source'], $this->editor('1001')['fill_up_form']['default']]);
        $this->assertSame($none, $this->bot('Page Uno'), 'the page reads as with no default at all');
        // The scheduled one still starts on its date, unless cancelled.
        $this->assertSame(['2026-12-25'], array_column(PageDefaults::scheduled('orders')['fill_up_form'], 'from'));
        $this->assertNull(PageDefaults::remove('orders', 'fill_up_form', '2026-12-25', 7));
        $this->travelTo(Carbon::parse('2026-12-25 08:00:00', 'Asia/Manila'));
        $this->assertArrayNotHasKey('fill_up_form', $this->bot('Page Uno'));
        $this->assertSame(['removed', 'removed'], array_column(PageDefaults::history('orders', 'fill_up_form'), 'state'));
        $this->assertSame('This default is not set.', PageDefaults::remove('orders', 'fill_up_form', '2026-12-25', 7));
    }
}
