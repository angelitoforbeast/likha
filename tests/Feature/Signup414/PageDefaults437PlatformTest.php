<?php

namespace Tests\Feature\Signup414;

use App\Services\Chatbot\ChatbotPage;
use App\Services\Chatbot\PageDefaults;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require_once __DIR__ . '/Signup414TestCase.php';

/**
 * Spec 437, the platform side: /platform/page-defaults for the platform admins only (437-1, 437-2), the same defaults
 * for every company's pages (437-9), and the fields the bot's editor reads through the identity API (437-3). Incepxion is
 * the server's company, Likha the second one; both are Orders companies.
 */
class PageDefaults437PlatformTest extends Signup414TestCase
{
    private const URL = self::INCEPXION . '/platform/page-defaults';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
        ], '--force' => true]);
        foreach ([['Luna Skin', '5001', 'likha'], ['Sol Shop', '6001', 'incepxion']] as [$name, $id, $co]) {
            DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'botcake', 'key' => 'page_id', 'value' => $id,
                'is_secret' => false, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('page_settings')->insert(['page_name' => $name, 'provider' => 'botcake', 'key' => 'token', 'value' => 'tok-437-' . $id,
                'is_secret' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->tagPage($name, $co);
        }
        Company::as('likha', fn () => app(PageSettings::class)->set('Luna Skin', 'chatbot', 'main_flow', 'Luna own main flow'));
    }

    private function today(): string
    {
        return now('Asia/Manila')->toDateString();
    }

    public function test_437_1_the_platform_admin_sets_schedules_and_reads_the_history_of_a_default(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin);
        $page = $this->get(self::URL);
        $page->assertOk()->assertSee('Default page content')->assertSee('Orders')->assertSee('Appointments')
            ->assertSee('Main flow')->assertSee('Fill-up form')->assertSee('After order 1 text')->assertSee('Price')
            ->assertSee('Effective from')->assertSee('data-platform-menu', false)->assertSee('Companies');
        $this->get(self::URL . '?type=appointments')->assertOk()->assertSee('After booking 1 text')->assertSee('Business name')
            ->assertDontSee('ITEM NAME IN JNT DASHBOARD')->assertDontSee('>Price<', false);
        $this->get(self::INCEPXION . '/platform/companies')->assertOk()->assertSee('Default page content');

        $tomorrow = now('Asia/Manila')->addDay()->toDateString();
        $this->post(self::URL, ['type' => 'orders', 'field' => 'fill_up_form', 'value' => "Name:\nMobile:\nAddress:", 'from' => $this->today()])->assertRedirect();
        $this->post(self::URL, ['type' => 'orders', 'field' => 'fill_up_form', 'value' => "Name:\nMobile:\nAddress:\nLandmark:", 'from' => $tomorrow])->assertRedirect();
        $this->post(self::URL, ['type' => 'orders', 'field' => 'fill_up_form', 'value' => "Name po:\nMobile:\nAddress:", 'from' => $this->today()])->assertRedirect();
        $this->post(self::URL, ['type' => 'appointments', 'field' => 'after_order_1', 'value' => 'Booked na po!', 'from' => $this->today()])->assertRedirect();

        $list = $this->get(self::URL)->assertOk();
        $list->assertSee('Since ' . $this->today())->assertSee('From ' . $tomorrow)->assertSee('Name po:')->assertSee('Landmark:');
        $this->assertSame("Name po:\nMobile:\nAddress:", PageDefaults::inUse('orders')['fill_up_form']['value']);
        $this->assertSame('Booked na po!', PageDefaults::inUse('appointments')['after_order_1']['value']);

        // History: every saved version, newest first, with its state and who saved it.
        $history = PageDefaults::history('orders', 'fill_up_form');
        $this->assertSame(['in_use', 'scheduled', 'replaced'], array_column($history, 'state'));
        $this->assertSame([$this->today(), $tomorrow, $this->today()], array_column($history, 'from'));
        $this->assertSame($admin->name, $history[0]['saved_by']);
        $this->get(self::URL . '/history?type=orders&field=fill_up_form')->assertOk()->assertSee('History: Fill-up form')
            ->assertSee('In use')->assertSee('Scheduled')->assertSee('Saved again')->assertSee('Name:');

        // Refused: a past date, an empty text, a field of the other type, an unknown type; nothing more is stored.
        $rows = DB::table('page_settings')->where('provider', PageDefaults::PROVIDER)->count();
        $this->post(self::URL, ['type' => 'orders', 'field' => 'main_flow', 'value' => 'x', 'from' => now('Asia/Manila')->subDay()->toDateString()])
            ->assertSessionHasErrors(['default' => 'Effective from: today or a later date.']);
        $this->post(self::URL, ['type' => 'orders', 'field' => 'main_flow', 'value' => ' ', 'from' => $this->today()])->assertSessionHasErrors('default');
        $this->post(self::URL, ['type' => 'appointments', 'field' => 'price', 'value' => '199', 'from' => $this->today()])->assertSessionHasErrors('default');
        $this->post(self::URL, ['type' => 'shop', 'field' => 'main_flow', 'value' => 'x', 'from' => $this->today()])->assertSessionHasErrors('default');
        $this->post(self::URL, ['type' => 'orders', 'field' => 'picture', 'value' => 'not a link', 'from' => $this->today()])->assertSessionHasErrors('default');
        $this->assertSame($rows, DB::table('page_settings')->where('provider', PageDefaults::PROVIDER)->count());
    }

    public function test_437_2_company_users_cannot_open_or_call_the_screen_or_reach_the_rows(): void
    {
        $admin = $this->platformAdmin();
        $this->assertNull(PageDefaults::save('orders', 'main_flow', 'Default main flow', $this->today(), $admin->id));
        $id = (int) DB::table('page_settings')->where('provider', PageDefaults::PROVIDER)->value('id');
        $before = DB::table('page_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        foreach ([['incepxion', 'CEO'], ['incepxion', 'Owner'], ['likha', 'CEO'], ['likha', 'Owner'], ['likha', 'Admin'], ['likha', 'Staff']] as [$co, $role]) {
            $this->actingAs($this->person($co, $role, null, 'Active', $role . ' ' . $co . ' ' . uniqid()));
            $this->get(self::URL)->assertNotFound();
            $this->get(self::URL . '?type=appointments')->assertNotFound();
            $this->get(self::URL . '/history?type=orders&field=main_flow')->assertNotFound();
            $this->post(self::URL, ['type' => 'orders', 'field' => 'main_flow', 'value' => 'Hacked', 'from' => $this->today()])->assertNotFound();
            $this->post(self::URL . '/remove', ['type' => 'orders', 'field' => 'main_flow', 'from' => $this->today()])->assertNotFound();
            $this->signOut();
        }
        $this->get(self::URL)->assertRedirect('/login');
        $this->assertEquals($before, DB::table('page_settings')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame('Default main flow', PageDefaults::inUse('orders')['main_flow']['value']);

        // The generic page settings never take or show these rows.
        $this->assertSame(['provider' => 'Default page content is set by the platform admins.'],
            app(PageSettings::class)->validate(PageDefaults::PAGE, PageDefaults::PROVIDER, 'orders.main_flow.20261216', 'x', true));
        $this->assertGreaterThan(0, $id);
        // No route of the bot (identity or any API route) reaches the defaults: the screen is the site's only.
        $api = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'page-default'))->map(fn ($r) => $r->uri())->values()->all();
        $this->assertSame(['platform/page-defaults', 'platform/page-defaults', 'platform/page-defaults/remove', 'platform/page-defaults/history'], $api);
    }

    public function test_437_9_the_defaults_are_the_same_for_every_company_and_the_bot_reads_what_a_field_uses(): void
    {
        $admin = $this->platformAdmin();
        $this->assertNull(PageDefaults::save('orders', 'main_flow', 'Platform main flow', $this->today(), $admin->id));
        $this->assertNull(PageDefaults::save('orders', 'fill_up_form', 'Platform form', $this->today(), $admin->id));

        // Both companies' Orders pages: an empty field takes the default; Luna's own Main flow stays its own.
        $luna = Company::as('likha', fn () => app(ChatbotPage::class)->botfields('Luna Skin'));
        $sol = Company::as('incepxion', fn () => app(ChatbotPage::class)->botfields('Sol Shop'));
        $this->assertSame(['Luna own main flow', 'Platform form'], [$luna['main_flow'], $luna['fill_up_form']]);
        $this->assertSame(['Platform main flow', 'Platform form'], [$sol['main_flow'], $sol['fill_up_form']]);
        $this->assertSame('Platform form', $luna['Fill-Up Form'], 'by the column label too');

        // The bot's editor (identity API, the site's own page action): value stays the page's own, with source and default.
        $ceo = $this->person('likha', 'CEO');
        $r = $this->api('GET', 'page-settings/page?page=5001', null, $ceo);
        $this->assertSame(200, $r->json('status'), $r->getContent());
        $fields = collect($r->json('body.fields'))->keyBy('key');
        $this->assertSame(['Luna own main flow', 'own', 'Platform main flow', $this->today()],
            [$fields['main_flow']['value'], $fields['main_flow']['source'], $fields['main_flow']['default'], $fields['main_flow']['default_since']]);
        $this->assertSame(['', 'default', 'Platform form', $this->today()],
            [$fields['fill_up_form']['value'], $fields['fill_up_form']['source'], $fields['fill_up_form']['default'], $fields['fill_up_form']['default_since']]);
        $this->assertSame(['empty', null], [$fields['loop_3_form']['source'], $fields['loop_3_form']['default']]);
    }
}
