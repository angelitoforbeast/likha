<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\ChatbotEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/** Spec 368b slice A, S-368b.3/.4: the 30-day purge of chatbot_events runs once per company, each over its own pages. */
class ChatbotEventsCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
        ]]);
        $this->travelTo('2026-11-20 12:00:00');
    }

    private function event(int $page, string $at, string $type = 'run_started'): void
    {
        DB::table('chatbot_events')->insert(['page_id' => $page, 'psid' => 7001, 'type' => $type, 'detail' => '{}', 'created_at' => $at]);
    }

    private function events(): void
    {
        foreach ([1001, 2001] as $p) {
            $this->event($p, '2026-10-01 10:00:00');           // older than 30 days: purged
            $this->event($p, '2026-10-01 10:00:00', 'order');  // orders are kept
            $this->event($p, '2026-11-19 10:00:00');           // recent: kept
        }
    }

    public function test_S_368b_3_each_company_purges_only_its_own_pages(): void
    {
        $this->twoCompanies();
        $this->events();
        DB::enableQueryLog();

        $this->assertSame(2, ChatbotEvents::prune());

        // Spec 401: the batch selects (the MIN(created_at) seeks read no page and are left out).
        $selects = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_starts_with($q, 'select') && str_contains($q, 'from "chatbot_events"') && str_contains($q, '"type" <>')));
        // Spec 401: a pass is a walk of created_at windows; one pass per company = the filter changes once, likha first.
        $passes = array_values(array_unique(array_map(fn ($q) => str_contains($q, 'is null') ? 'likha' : 'incepxion', $selects)));
        $changes = 0;
        foreach ($selects as $k => $q) if ($k > 0 && str_contains($q, 'is null') !== str_contains($selects[$k - 1], 'is null')) $changes++;
        $this->assertSame(['likha', 'incepxion'], $passes, 'one pass per company');
        $this->assertSame(1, $changes, 'one pass per company');
        // Spec 368c D9: two active companies, so the default company keeps its own pages and the rows with no page id.
        $this->assertStringContainsString('("page_id" in (?) or "page_id" is null', $selects[0], 'likha (the default): its own pages and rows with no page');
        $this->assertMatchesRegularExpression('/"page_id" in \(/', end($selects), 'incepxion: its own pages only');
        $this->assertSame([1001, 1001, 2001, 2001], DB::table('chatbot_events')->orderBy('page_id')->pluck('page_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_S_368b_4_one_company_purges_with_todays_sql(): void
    {
        $this->events();
        DB::enableQueryLog();

        $this->assertSame(2, ChatbotEvents::prune());

        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('page_id', $sql);
        $this->assertStringNotContainsString('page_settings', $sql);
    }
}
