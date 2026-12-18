<?php

namespace Tests\Feature\NightRun;

use App\Services\AstraEncoder;
use App\Services\MacroChecker;
use App\Support\Company;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 428: the KEY evidence line of an Astra row names where the API key came from. The company key source (the
 * company's own config row) had no label, so every row of a company reading its key that way failed before the model
 * call. Every source gets a label; a source without one shows its own name and never stops the row.
 */
class AstraKeySourceLabelTest extends NightAstraTestCase
{
    private static ?array $maps = null;

    private function maps(): array
    {
        return self::$maps ??= MacroChecker::loadAddressMaps();
    }

    /** The server's default company reads its Astra key from its own company config row (no key on the settings page). */
    private function companyKeyOnly(): void
    {
        config(['company.default' => 'likha', 'company.rows' => true]);
        AstraEncoder::storeApiKey(null);
        DB::table('app_settings')->insert([
            'key' => 'company.likha.config.services.openai.astra_encoder_key',
            'value' => Crypt::encryptString('company-key-not-real-9876'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Company::flush();
        $this->assertSame('company', AstraEncoder::apiKeyInfo()['source']);
    }

    public function test_428_1_a_company_key_row_runs_past_the_key_step_with_a_plain_label(): void
    {
        $this->companyKeyOnly();
        Http::fake(['api.openai.com/v1/responses' => Http::response($this->goodAnswer())]);

        $result = (new AstraEncoder())->processRow($this->order()->id, $this->maps());

        $this->assertSame('KEY: company settings', $result['log']['evidence'][0]);
        $this->assertSame('fixed', $result['status']);
        $this->assertSame('company', $result['log']['summary']['key_source']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer company-key-not-real-9876'));
    }

    public function test_428_2_the_existing_sources_keep_their_labels(): void
    {
        $this->assertSame('settings page (database)', AstraEncoder::keySourceLabel('settings'));
        $this->assertSame('.env ASTRA_ENCODER_API_KEY', AstraEncoder::keySourceLabel('env_astra'));
        $this->assertSame('.env OPENAI_API_KEY', AstraEncoder::keySourceLabel('env_openai'));
        $this->assertSame('WALA', AstraEncoder::keySourceLabel('wala'));

        // The settings page key (set by the base case) still gives the same line on a real row.
        Http::fake(['api.openai.com/v1/responses' => Http::response($this->goodAnswer())]);
        $result = (new AstraEncoder())->processRow($this->order()->id, $this->maps());
        $this->assertSame('KEY: settings page (database)', $result['log']['evidence'][0]);
    }

    public function test_428_3_an_unknown_source_shows_its_own_name(): void
    {
        $this->assertSame('some_future_source', AstraEncoder::keySourceLabel('some_future_source'));
        $this->assertSame('', AstraEncoder::keySourceLabel(''));
    }

    public function test_428_4_the_checker_1_settings_page_labels_the_company_source(): void
    {
        $this->companyKeyOnly();
        $this->withoutVite();
        // Every view goes through the AppServiceProvider composer that counts the user's tasks.
        if (!Schema::hasTable('tasks')) {
            Schema::create('tasks', function (\Illuminate\Database\Schema\Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('status')->nullable();
                $t->timestamps();
            });
        }
        $this->actingAs($this->user());

        $html = $this->get('/encoder/checker_1/settings')->assertStatus(200)->getContent();

        $this->assertMatchesRegularExpression('/<span class="[^"]*bg-gray-100 text-gray-700[^"]*">\s*Company settings\s*<\/span>/', $html);
        $this->assertStringContainsString('…9876', $html);
    }
}
