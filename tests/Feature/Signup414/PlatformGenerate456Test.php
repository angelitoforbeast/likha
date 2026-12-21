<?php

namespace Tests\Feature\Signup414;

use App\Models\PageSetting;
use App\Services\Chatbot\GenerateOffer;
use App\Services\Chatbot\GenerateTemplates;
use Illuminate\Support\Facades\Artisan;

require_once __DIR__ . '/Signup414TestCase.php';

/**
 * Spec 456, the platform side: the Generate templates on Platform > Default flow (/platform/page-defaults: one set for
 * every company, an edit is a row of the platform's own `_all` settings page over the repo's data file) and, amendments
 * 456-1..3, where Generate may first show the shipping fee, per company on /platform/companies. Platform admins only,
 * on the platform's own host.
 */
class PlatformGenerate456Test extends Signup414TestCase
{
    private const URL = self::INCEPXION . '/platform/page-defaults';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
        ], '--force' => true]);
    }

    public function test_S_456_the_platform_admin_edits_and_resets_a_generate_template(): void
    {
        $admin = $this->platformAdmin();
        $this->actingAs($admin);
        $this->get(self::URL)->assertOk()->assertSee('Generate templates')->assertSee('Main Flow')->assertSee('Seq 20')
            ->assertSee('Loop 2 prompt (Prompt 2)')->assertSee('Loop 1 prompt (Prompt 1) — Pure Selling')->assertDontSee('data-template-form', false);
        $this->get(self::URL . '?template=fill_up_form')->assertOk()->assertSee('data-template-form="fill_up_form"', false)
            ->assertSee('Paki-fill out nalang po nito')->assertSee('The house text from the data file.');

        $this->post(self::URL . '/templates', ['name' => 'fill_up_form', 'text' => "📩 Paki-fill out po:\r\n• Name:"])->assertRedirect()->assertSessionHas('success');
        $this->assertSame("📩 Paki-fill out po:\n• Name:", GenerateTemplates::get('fill_up_form'));
        $row = PageSetting::where('provider', GenerateTemplates::PROVIDER)->where('active', true)->first();
        $this->assertSame([GenerateTemplates::PAGE, 'house.fill_up_form', (int) $admin->id], [$row->page_name, $row->key, (int) $row->created_by]);
        $this->get(self::URL . '?template=fill_up_form')->assertSee('Edited on this site.')->assertSee('Reset to the house text');
        // A prompt of a price mode has its own key.
        $this->post(self::URL . '/templates', ['name' => 'prompt_1@pure', 'text' => 'Bago po {{PURE_SELLING_LINE}}'])->assertSessionHas('success');
        $this->assertSame('Bago po {{PURE_SELLING_LINE}}', GenerateTemplates::prompt('prompt_1', 'pure'));
        $this->assertTrue(PageSetting::where('key', 'house.prompt_1.mode.pure')->where('active', true)->exists());

        // Refused: a template that cannot be read, an unknown one.
        $this->post(self::URL . '/templates', ['name' => 'main_flow', 'text' => '{{#if paid}}no end'])->assertSessionHasErrors('template');
        $this->post(self::URL . '/templates', ['name' => 'seq_99', 'text' => 'x'])->assertSessionHasErrors('template');
        $this->assertSame(GenerateTemplates::file()['entries']['main_flow'], GenerateTemplates::get('main_flow'));

        // Reset: the house text again; the edit kept as history.
        $this->post(self::URL . '/templates/reset', ['name' => 'fill_up_form'])->assertSessionHas('success');
        $this->assertSame(GenerateTemplates::file()['entries']['fill_up_form'], GenerateTemplates::get('fill_up_form'));
        $this->assertTrue(PageSetting::where('key', 'house.fill_up_form')->where('active', false)->whereNotNull('replaced_at')->exists());
        // Saving the house text itself is a reset too (no row that only repeats the file).
        $this->post(self::URL . '/templates', ['name' => 'prompt_1@pure', 'text' => GenerateTemplates::file()['entries']['prompt_1@pure']])->assertSessionHas('success');
        $this->assertFalse(PageSetting::where('key', 'house.prompt_1.mode.pure')->where('active', true)->exists());
    }

    public function test_S_456_2_the_platform_admin_sets_where_the_shipping_fee_may_first_show_per_company(): void
    {
        $this->actingAs($this->platformAdmin());
        $page = $this->get(self::INCEPXION . '/platform/companies')->assertOk()->assertSee('Shipping fee in Generate')->assertSee('data-shipping-display-form="likha"', false);
        $page->assertSee('Main Flow only (the fee shows at once)');
        $this->assertSame(GenerateOffer::UPFRONT, GenerateOffer::display('likha'));

        $this->post(self::INCEPXION . '/platform/companies/likha/shipping-display', ['shipping_display' => 'later'])->assertRedirect('/platform/companies')->assertSessionHas('success');
        $this->assertSame(GenerateOffer::LATER, GenerateOffer::display('likha'));
        $this->assertSame(['main_flow', 'loop_1', 'loop_2', 'loop_3'], array_keys(GenerateOffer::choices('likha')));
        $this->assertSame(GenerateOffer::UPFRONT, GenerateOffer::display('incepxion'), 'another company is not changed');
        $this->post(self::INCEPXION . '/platform/companies/likha/shipping-display', ['shipping_display' => 'loop_2'])->assertSessionHasErrors('shipping_display');
        $this->post(self::INCEPXION . '/platform/companies/nobody/shipping-display', ['shipping_display' => 'later'])->assertNotFound();
        $this->post(self::INCEPXION . '/platform/companies/likha/shipping-display', ['shipping_display' => 'upfront'])->assertSessionHas('success');
        $this->assertSame(GenerateOffer::UPFRONT, GenerateOffer::display('likha'));
    }

    /** Amendment 456-7 (9): the companies screen reads every company's shipping setting at once, not once a row. */
    public function test_S_456_7_9_the_companies_screen_reads_the_shipping_settings_once(): void
    {
        $this->actingAs($this->platformAdmin());
        $this->post(self::INCEPXION . '/platform/companies/likha/shipping-display', ['shipping_display' => 'later'])->assertSessionHas('success');
        GenerateOffer::forget();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $page = $this->get(self::INCEPXION . '/platform/companies')->assertOk();
        $reads = array_filter(\Illuminate\Support\Facades\DB::getQueryLog(), fn ($q) => (bool) array_filter($q['bindings'], fn ($b) => is_string($b) && str_ends_with($b, '.' . GenerateOffer::SETTING)));
        $this->assertCount(1, $reads, 'one read for every company');
        $this->assertGreaterThanOrEqual(2, count(reset($reads)['bindings']), 'the read covers every company on the screen');
        // Each row still shows its own value.
        $html = $page->getContent();
        preg_match('#data-shipping-display-form="likha".*?</form>#s', $html, $m);
        $this->assertStringContainsString('value="later" selected', $m[0]);
        preg_match('#data-shipping-display-form="incepxion".*?</form>#s', $html, $m);
        $this->assertStringContainsString('value="upfront" selected', $m[0]);
    }

    public function test_S_456_only_platform_admins_on_the_platform_host_reach_them(): void
    {
        $this->actingAs($this->person('likha', 'CEO'));
        $this->get(self::URL . '?template=main_flow')->assertNotFound();
        $this->post(self::URL . '/templates', ['name' => 'fill_up_form', 'text' => 'x'])->assertNotFound();
        $this->post(self::URL . '/templates/reset', ['name' => 'fill_up_form'])->assertNotFound();
        $this->post(self::INCEPXION . '/platform/companies/likha/shipping-display', ['shipping_display' => 'later'])->assertNotFound();
        $this->assertSame(GenerateOffer::UPFRONT, GenerateOffer::display('likha'));
        $this->assertSame(0, PageSetting::where('provider', GenerateTemplates::PROVIDER)->count());
        // A platform admin on likhaaitech.com: not there either.
        $this->actingAs($this->platformAdmin());
        $this->post(self::LIKHA . '/platform/page-defaults/templates', ['name' => 'fill_up_form', 'text' => 'x'])->assertNotFound();
    }
}
