<?php

namespace Tests\Feature\Company;

use App\Services\Chatbot\ForbeastSite;
use App\Services\SiteRead\SiteIdentity;
use App\Support\ChecklistText;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Spec 368 review fix 1: a server whose database has no company rows yet (before the seed migration ran, or with it
 * failed) keeps today's values. The company list then comes from config/company.php as shipped, not from the tests.
 */
class NoCompanyRowsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_04_10_000003_create_app_settings_table.php']]);
        // The list exactly as config/company.php ships it (TestCase sets its own).
        config(['company.list' => (require config_path('company.php'))['list'], 'company.rows' => false]);
        Company::reset();
    }

    public static function servers(): array
    {
        return [
            'likha server' => ['likha', 'https://likhaaitech.com', 'incepxion'],
            'incepxion server' => ['incepxion', 'https://incepxion.pro', 'likha'],
        ];
    }

    private function server(string $co, string $url): void
    {
        $this->assertSame(0, DB::table('app_settings')->where('key', 'like', 'company.%')->count(), 'no company rows');
        config(['company.default' => $co, 'app.url' => $url]);
        Company::reset();
    }

    #[DataProvider('servers')]
    public function test_ref_prefix_is_todays_LIKHA(string $co, string $url): void
    {
        $this->server($co, $url);
        $this->assertSame('LIKHA', Company::refPrefix());
    }

    #[DataProvider('servers')]
    public function test_site_identity_answers_the_server(string $co, string $url): void
    {
        $this->server($co, $url);
        $this->assertSame($co, SiteIdentity::current());
    }

    #[DataProvider('servers')]
    public function test_forbeast_transfer_still_has_the_other_site(string $co, string $url, string $other): void
    {
        $this->server($co, $url);
        $this->assertSame(['likha', 'incepxion'], array_keys(ForbeastSite::sites()));
        $this->assertSame($other, ForbeastSite::other($co));
        $this->assertTrue(ForbeastSite::known($other));
    }

    #[DataProvider('servers')]
    public function test_checklist_site_links_still_link(string $co, string $url): void
    {
        $this->server($co, $url);
        $html = (string) ChecklistText::render('See likhaaitech.com/daily-output and www.incepxion.pro/orders.');
        $this->assertStringContainsString('href="/daily-output"', $html);
        $this->assertStringContainsString('href="/orders"', $html);
    }

    #[DataProvider('servers')]
    public function test_company_check_passes(string $co, string $url): void
    {
        $this->server($co, $url);
        $this->assertNull(Company::problem());
    }
}
