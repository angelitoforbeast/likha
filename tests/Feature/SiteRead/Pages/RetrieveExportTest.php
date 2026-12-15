<?php

namespace Tests\Feature\SiteRead\Pages;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 396 S-396.2: the Retrieve export for the bot. The `retrieve_export` page read answers a one-time site URL; that
 * URL answers exactly the site export's JSON for the same filters, once, within 120 s, readable by the bot's browser
 * (the API's CORS, no credentials). The bot never holds the rows (its side is in bot spec 099).
 */
class RetrieveExportTest extends MarketingPagesTestCase
{
    /** The read's data: url, expires_at, date_from, date_to. */
    private function link(string $query = '', int $siteUser = self::MARKETING, array $o = []): array
    {
        $env = $this->okData($this->pageRead('retrieve_export', $query, $siteUser, $o));

        return $env['data'];
    }

    private function download(string $url, array $headers = [])
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return $this->send('GET', $path, $headers + ['Origin' => 'https://gateway.test']);
    }

    public static function filters(): array
    {
        return [
            'range' => ['date_from=2026-12-04&date_to=2026-12-05', '?date_from=2026-12-04&date_to=2026-12-05'],
            'yesterday' => ['', ''],
            'last 7 with a name' => ['preset=last7&name_contains=a', '?preset=last7&name_contains=a'],
        ];
    }

    #[DataProvider('filters')]
    public function test_S_396_2_the_url_answers_the_sites_own_export_for_the_same_filters(string $query, string $web): void
    {
        $expected = $this->webJson('/pancake/retrieve2/export' . $web, self::MARKETING)->assertOk()->getContent();
        $link = $this->link($query);

        $this->assertMatchesRegularExpression('#^https://likhaaitech\.com/api/gateway/site/exports/[0-9a-f]{64}$#', $link['url']);
        $this->assertSame('2026-12-05T10:02:00+08:00', $link['expires_at']);
        $r = $this->download($link['url']);
        $r->assertOk();
        $this->assertSame($expected, $r->getContent(), 'the same bytes as the site export');
        $this->assertSame('*', $r->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($r->headers->get('Access-Control-Allow-Credentials'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    public function test_S_396_2_the_export_has_the_rows_with_their_chat_text(): void
    {
        $j = json_decode($this->download($this->link('date_from=2026-12-04&date_to=2026-12-05')['url'])->getContent(), true);

        $this->assertSame(3, $j['count']);
        $this->assertSame("line one\nline two", $j['rows'][1]['customers_chat']);
    }

    public function test_S_396_2_the_url_works_once_and_for_120_seconds_only(): void
    {
        $url = $this->link()['url'];
        $this->download($url)->assertOk();
        $this->download($url)->assertNotFound();

        $late = $this->link()['url'];
        $this->travel(121)->seconds();
        $this->download($late)->assertNotFound();

        $this->send('GET', '/api/gateway/site/exports/' . str_repeat('a', 64))->assertNotFound();
        $this->send('GET', '/api/gateway/site/exports/short')->assertNotFound();
    }

    public function test_S_396_2_a_person_made_inactive_before_the_download_gets_nothing(): void
    {
        $url = $this->link()['url'];
        DB::table('employee_profiles')->where('user_id', self::MARKETING)->update(['status' => 'Inactive']);

        $r = $this->download($url);
        $r->assertForbidden();
        $this->assertStringNotContainsString('Lia', $r->getContent());
    }

    public function test_S_396_2_an_export_query_over_its_time_limit_answers_too_slow_and_nothing_else(): void
    {
        $url = $this->link()['url'];
        DB::connection()->beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'from "pancake_conversations"')) {
                $pdo = new \PDOException('Query execution was interrupted');
                $pdo->errorInfo = ['HY000', 3024, 'Query execution was interrupted'];
                throw new \Illuminate\Database\QueryException('sqlite', $sql, [], $pdo);
            }
        });

        $r = $this->download($url);
        $r->assertStatus(503);
        $this->assertSame(['error' => 'too_slow'], $r->json());
    }

    public function test_S_396_2_a_role_whose_menu_hides_retrieve_gets_no_link(): void
    {
        $this->assertError($this->pageRead('retrieve_export', '', self::ENCODER), 403, 'actor');
        $this->assertError($this->pageRead('retrieve_export', 'date_from=2026-11-01&date_to=2026-12-05'), 422, 'filters');
    }
}
