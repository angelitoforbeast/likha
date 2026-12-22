<?php

namespace Tests\Feature\Settings462;

use App\Models\User;
use App\Services\Meta\MetaApp;
use App\Services\Meta\MetaAppSettings;
use App\Services\PageSettings;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Signup414\Signup414TestCase;

require_once __DIR__ . '/../Signup414/Signup414TestCase.php';

/**
 * Spec 462 tests: the 414 setup (Incepxion the server's company at https://incepxion.pro and the platform's host, Likha
 * the second company at https://likhaaitech.com, the identity API on) plus the tables the settings page counts from
 * (page_settings, fee_settings, jnt_accounts). Every secret below is a test-only value.
 */
abstract class CompanySettingsTestCase extends Signup414TestCase
{
    protected const AI_KEY = 'sk-test462-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaQ9Z7';
    protected const AI_LAST4 = 'Q9Z7';
    protected const BOTCAKE_TOKEN = 'botcake-test462-token-bbbbbbbbbbbbbbbbbbbbK3W8';
    protected const BOTCAKE_LAST4 = 'K3W8';
    protected const META_SECRET = 'meta-test462-secret-ccccccccccccccccccJ5V2';
    protected const META_LAST4 = 'J5V2';
    protected const META_VERIFY = 'meta-test462-verify-ddddddddddddddH6T4';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_03_05_000001_create_fee_settings_table.php',
            'database/migrations/2026_04_09_000001_create_jnt_accounts_table.php',
            'database/migrations/2026_10_17_100000_create_page_settings_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_12_10_368200_add_host_scope_to_item_and_supply_tables.php',
            'database/migrations/2026_12_13_368810_add_host_scope_to_page_level_tables.php',
        ], '--force' => true]);
        DB::table('fee_settings')->delete();
        // The fake disk in a folder of this process only: parallel processes empty the shared one in their setUp.
        $this->disk = storage_path('framework/testing/disks/local-462-' . getmypid());
        (new \Illuminate\Filesystem\Filesystem)->cleanDirectory($this->disk);
        \Illuminate\Support\Facades\Storage::set('local', \Illuminate\Support\Facades\Storage::createLocalDriver(['root' => $this->disk]));
        // The Meta app's saved-rows marker in a file of this test only, as MetaTestCase does (storage/ is shared).
        $this->marker = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'meta-app-rows-' . bin2hex(random_bytes(6));
        config(['services.meta_app.rows_marker' => $this->marker]);
        MetaApp::forget();
    }

    private string $marker = '';

    private string $disk = '';

    protected function tearDown(): void
    {
        if ($this->marker !== '' && is_file($this->marker)) @unlink($this->marker);
        if ($this->disk !== '') (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->disk);
        parent::tearDown();
    }

    /** The page as $user on $host. */
    protected function settingsPage(User $user, string $host = self::INCEPXION): string
    {
        return $this->actingAs($user)->get($host . '/company/settings')->assertOk()->getContent();
    }

    /** Two AI keys of $co (one turned off), saved as the AI keys screen saves them. */
    protected function seedAiKeys(string $co): void
    {
        Company::as($co, function () {
            $s = app(PageSettings::class);
            foreach (['1a2b3c4d' => true, '5e6f7a8b' => false] as $id => $on) {
                $s->set(Company::allPage(), 'ai_keys', 'k' . $id . '.info', json_encode(['provider' => 'openai', 'label' => 'Key ' . $id,
                    'last4' => self::AI_LAST4, 'hash' => hash('sha256', self::AI_KEY . $id), 'enabled' => $on, 'added_at' => now()->toIso8601String()]), false, null, true);
                $s->set(Company::allPage(), 'ai_keys', 'k' . $id . '.secret', self::AI_KEY, true, null, true);
            }
        });
    }

    /** One Botcake account of $co, saved as the Botcake accounts screen saves it. */
    protected function seedBotcake(string $co): void
    {
        Company::as($co, function () {
            $s = app(PageSettings::class);
            $s->set(Company::allPage(), 'botcake_accounts', 'a9c8b7a6.info', json_encode(['label' => 'Main', 'user_id' => '77',
                'hash' => hash('sha256', self::BOTCAKE_TOKEN), 'added_at' => now()->toIso8601String()]), false, null, true);
            $s->set(Company::allPage(), 'botcake_accounts', 'a9c8b7a6.token', self::BOTCAKE_TOKEN, true, null, true);
        });
    }

    /** The server's Meta app (part E rows). */
    protected function seedMetaApp(): void
    {
        MetaAppSettings::save(['app_id' => '1234567890123', 'app_secret' => self::META_SECRET, 'verify_token' => self::META_VERIFY], [], 1);
        MetaApp::forget();
    }

    /** A connected Meta page of $co. */
    protected function seedMetaPage(string $co, string $page): void
    {
        Company::as($co, function () use ($page, $co) {
            $s = app(PageSettings::class);
            // As MetaConnect connects a page: its company row first, then the page id and the token.
            $s->set($page, Company::PROVIDER, Company::KEY, $co, false, null, true);
            $s->set($page, 'meta', 'page_id', (string) random_int(100000000000, 999999999999), false, null, true);
            $s->set($page, 'meta', 'token', 'EAAtest462pagetoken' . $page, true, null, true);
        });
        Company::flush();
    }

    protected function seedFees(string $co, string $date = '2026-12-01'): void
    {
        foreach (['cod_fee_rate' => 0.02, 'cod_fee_vat_rate' => 0.12, 'shipping_fee_per_order' => 85] as $key => $v) {
            DB::table('fee_settings')->insert(['setting_key' => $key, 'setting_value' => $v, 'effective_date' => $date, 'host_scope' => $co,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** The cards of the page: [href => [title, status]] read from the data attributes. */
    protected function cards(string $html): array
    {
        preg_match_all('/<a [^>]*data-settings-card="([^"]+)"[^>]*href="([^"]+)"[^>]*>(.*?)<\/a>/s', $html, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $c) {
            preg_match('/data-card-status[^>]*>(.*?)</s', $c[3], $st);
            $out[$c[1]] = ['href' => html_entity_decode($c[2]), 'status' => isset($st[1]) ? trim(html_entity_decode($st[1])) : null];
        }

        return $out;
    }

    /** The section headings of the page, in order. */
    protected function sections(string $html): array
    {
        preg_match_all('/<h2 [^>]*data-settings-section[^>]*>(.*?)<\/h2>/s', $html, $m);

        return array_map(fn ($s) => trim(html_entity_decode(strip_tags($s))), $m[1]);
    }
}
