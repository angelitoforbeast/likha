<?php

namespace Tests\Feature\SiteRead;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 354, case 354.1: a signed, allowed request reads this site; the off switch and an unknown site return nothing. */
class SiteReadAccessTest extends SiteReadTestCase
{
    #[DataProvider('sites')]
    public function test_354_1_a_signed_allowed_request_gets_200_naming_this_site(string $site): void
    {
        $this->onSite($site);
        $this->page('Page Uno', '1001');
        $this->reply();
        foreach (['replies' => 'date=2026-12-05', 'results' => '', 'nav' => ''] as $route => $query) {
            $r = $this->read($route, $query);
            $this->assertContains($r->getStatusCode(), [200, 202], $route . ': ' . $r->getContent());
            $this->assertSame($site, json_decode($r->getContent(), true)['site']);
        }
    }

    #[DataProvider('sites')]
    public function test_354_1_a_missing_or_blank_row_turns_the_api_off(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        foreach ([null, '', '   '] as $value) {
            $this->actors($value);
            foreach (['replies' => 'date=2026-12-05', 'results' => '', 'nav' => ''] as $route => $query) {
                \Tests\Feature\SiteRead\RecordingStore::$written = [];
                $this->assertError($this->read($route, $query), 404, 'not_enabled');
                $this->assertSame([], $this->writtenKeys(), 'nothing but the IP counter is written');
            }
        }
    }

    #[DataProvider('sites')]
    public function test_354_1_a_malformed_row_refuses_every_read(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        foreach (['forbeast:42,', 'forbeast:042', 'forbeast:42,,incepxionbot:7', 'botcake:42', 'forbeast 42', 'forbeast:42;incepxionbot:7', 'forbeast:', ':42',
            'forbeast:12345678901234567890', "forbeast:42\nincepxionbot:7"] as $value) {
            $this->actors($value);
            foreach (['replies' => 'date=2026-12-05', 'results' => '', 'nav' => ''] as $route => $query) {
                $this->assertError($this->read($route, $query), 503, 'unavailable');
            }
        }
        // Spaces around a pair are allowed.
        $this->actors(' incepxionbot:7 , forbeast:42 ');
        $this->read('nav')->assertOk();
    }

    #[DataProvider('sites')]
    public function test_354_1_an_unknown_site_returns_nothing(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        foreach (['https://localhost', 'https://likhaaitech.com.evil.test', 'https://app.likhaaitech.com', 'https://incepxion.pro.example', '', 'not a url'] as $url) {
            config(['app.url' => $url]);
            $r = $this->send('GET', '/api/gateway/site/reads/nav', $this->signedHeaders('nav'));
            $this->assertError($r, 503, 'unavailable');
        }
    }

    #[DataProvider('sites')]
    public function test_354_1_no_code_default_migration_or_seeder_turns_it_on(string $site): void
    {
        $this->onSite($site);
        // The migrations this test ran (app_settings included) leave the row absent, and no migration, seeder or config names it.
        $this->actors(null);
        $this->assertNull(DB::table('app_settings')->where('key', 'site_read.actors')->value('value'));
        $this->assertError($this->read('nav'), 404, 'not_enabled');
        $this->assertSame(0, preg_match_all('/site_read\.actors/', implode("\n", array_map('file_get_contents', array_merge(
            glob(base_path('database/migrations/*.php')), glob(base_path('database/seeders/*.php')), glob(base_path('config/*.php')))))));
    }
}
