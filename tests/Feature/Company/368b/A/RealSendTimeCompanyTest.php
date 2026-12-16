<?php

namespace Tests\Feature\Company\S368b\A;

use App\Services\Chatbot\RealSendTime;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Chatblast\ChatblastTestCase;

require_once __DIR__ . '/TwoCompanies.php';

/** Spec 368b slice A, S-368b.1/.4: the Forbeast real send time (pending, unconfirmed, lags) counts the company's pages only. */
class RealSendTimeCompanyTest extends ChatblastTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_inbox_indexes.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_30_098000_add_raw_to_chatbot_replies.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
            'database/migrations/2026_11_06_100000_add_chat_index_to_chatbot_replies.php',
            'database/migrations/2026_11_09_100000_add_via_to_chatbot_replies.php',
            'database/migrations/2026_11_11_100000_add_real_send_to_chatbot_replies.php',
        ]]);
        $this->travelTo('2026-10-26 20:00:00');
    }

    private function reply(string $page, string $at, ?string $confirmed = null, int $psid = 7001): void
    {
        DB::table('chatbot_replies')->insert(['page_id' => (int) $page, 'psid' => $psid, 'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent', 'http' => 202,
            'sent_at' => $at, 'via' => 'forbeast'] + ($confirmed ? ['confirmed_status' => 'sent', 'confirmed_at' => $confirmed] : []));
    }

    private function seedReplies(): void
    {
        foreach (['1001', '2001'] as $p) {
            $this->reply($p, '2026-10-26 10:00:00', '2026-10-26 10:00:30');        // delivered, 30 s lag
            $this->reply($p, '2026-10-26 19:58:00', null, 7002);                   // pending now
        }
    }

    public function test_S_368b_1_each_company_counts_its_own_pages(): void
    {
        $this->twoCompanies();
        $this->seedReplies();
        $rst = app(RealSendTime::class);

        $this->assertTrue(Company::as('likha', fn () => $rst->available()));
        $this->assertSame([1001], Company::as('likha', fn () => array_keys($rst->pending(null))));
        $this->assertSame([2001], Company::as('incepxion', fn () => array_keys($rst->pending(null))));
        $this->assertSame([30], Company::as('incepxion', fn () => $rst->lags('2026-10-26 00:00:00', '2026-10-27 00:00:00', null)));

        // A company with no confirmed send of its own is "not available", whatever the other company has.
        DB::table('chatbot_replies')->where('page_id', 2001)->delete();
        $this->assertFalse(Company::as('incepxion', fn () => $rst->available()));
        $this->assertTrue(Company::as('likha', fn () => $rst->available()));
    }

    private function firstConfirmed(): ?string
    {
        $rst = app(RealSendTime::class);

        return (fn () => $this->firstConfirmed())->call($rst);
    }

    /** Spec 372u: the other company's page has the oldest confirmed send, so a scoped read would differ per company. */
    private function seedFirstConfirms(): void
    {
        $this->reply('2001', '2026-10-20 08:00:00', '2026-10-20 08:00:05', 7101);
        $this->reply('1001', '2026-10-22 09:00:00', '2026-10-22 09:00:05', 7102);
    }

    public function test_372u_first_confirmed_is_the_same_with_one_and_two_companies(): void
    {
        $this->seedFirstConfirms();
        $one = $this->firstConfirmed();
        $this->assertSame('2026-10-20 08:00:00', $one);

        $this->twoCompanies();
        Cache::flush();
        $this->assertSame($one, Company::as('likha', fn () => $this->firstConfirmed()));
        Cache::flush();
        $this->assertSame($one, Company::as('incepxion', fn () => $this->firstConfirmed()));

        $this->deactivate(); // production today: two companies, one inactive
        Cache::flush();
        $this->assertSame($one, Company::as('likha', fn () => $this->firstConfirmed()));
    }

    public function test_372u_first_confirmed_query_has_no_page_clause_with_two_companies(): void
    {
        $this->twoCompanies();
        $this->deactivate();
        $this->seedFirstConfirms();
        DB::flushQueryLog();
        DB::enableQueryLog();
        Company::as('likha', fn () => $this->firstConfirmed());
        $queries = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'chatbot_replies')));
        DB::disableQueryLog();

        $this->assertNotEmpty($queries);
        foreach ($queries as $q) {
            $this->assertStringContainsString('min(', strtolower($q));
            $this->assertStringNotContainsString('page_id', $q);
        }
    }

    public function test_372u_first_confirmed_is_cached_under_one_key_for_every_company(): void
    {
        $this->twoCompanies();
        $this->seedFirstConfirms();
        $this->assertSame('2026-10-20 08:00:00', Company::as('likha', fn () => $this->firstConfirmed()));
        $this->assertSame(['at' => '2026-10-20 08:00:00'], Cache::get(RealSendTime::FIRST_CONFIRMED_KEY));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame('2026-10-20 08:00:00', Company::as('incepxion', fn () => $this->firstConfirmed()));
        $this->assertSame([], DB::getQueryLog()); // the other company reads the same cached value
        DB::disableQueryLog();

        // Spec 401: a found date is kept for a day (was 10 minutes), then read again.
        $this->travel(11)->minutes();
        DB::table('chatbot_replies')->delete();
        $this->assertSame('2026-10-20 08:00:00', $this->firstConfirmed());
        $this->travel(1)->days();
        $this->assertNull($this->firstConfirmed());
    }

    /** The value before spec 401: one MIN per status over both gateways (via IN). */
    private function firstConfirmedBefore(): ?string
    {
        $mins = array_filter(array_map(fn ($s) => DB::table('chatbot_replies')->whereIn('via', \App\Services\Chatbot\Gateways::ALL)->where('confirmed_status', $s)->min('sent_at'),
            \App\Services\Chatbot\SendStatus::STATUSES));

        return $mins ? (string) min($mins) : null;
    }

    public function test_S_401_5_first_confirmed_is_todays_value_for_mixed_via_rows_with_one_min_per_via_and_status(): void
    {
        $row = fn (string $at, ?string $via, ?string $status) => DB::table('chatbot_replies')->insert(['page_id' => 1001, 'psid' => 7001, 'node_id' => 'n2',
            'kind' => 'send', 'status' => 'sent', 'http' => 202, 'sent_at' => $at, 'via' => $via]
            + ($status ? ['confirmed_status' => $status, 'confirmed_at' => $at] : []));
        $row('2026-10-10 08:00:00', null, 'sent');                // no gateway: not counted
        $row('2026-10-11 08:00:00', 'botcake', 'sent');           // another via: not counted
        $row('2026-10-12 08:00:00', 'forbeast', null);            // not confirmed: not counted
        $row('2026-10-12 09:00:00', 'forbeast', 'unknown');       // a status outside STATUSES: not counted
        $row('2026-10-15 08:00:00', 'forbeast', 'sent');
        $row('2026-10-14 08:00:00', 'incepxionbot', 'failed');    // the oldest counted row
        $row('2026-10-16 08:00:00', 'incepxionbot', 'partial');
        $before = $this->firstConfirmedBefore();
        $this->assertSame('2026-10-14 08:00:00', $before);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame($before, $this->firstConfirmed());
        $queries = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'chatbot_replies')));
        DB::disableQueryLog();

        $this->assertCount(count(\App\Services\Chatbot\Gateways::ALL) * count(\App\Services\Chatbot\SendStatus::STATUSES), $queries);
        $pairs = [];
        foreach ($queries as $q) {
            $this->assertStringContainsString('min("sent_at")', $q['query']);
            $this->assertStringContainsString('"via" = ? and "confirmed_status" = ?', $q['query']);
            $this->assertStringNotContainsString(' in (', $q['query']);
            $pairs[] = implode('|', $q['bindings']);
        }
        $this->assertSame(['forbeast|sent', 'forbeast|partial', 'forbeast|failed', 'incepxionbot|sent', 'incepxionbot|partial', 'incepxionbot|failed'], $pairs);

        // No confirmed send of a gateway left: null, as before.
        foreach (['sent', 'partial', 'failed'] as $s) DB::table('chatbot_replies')->where('confirmed_status', $s)->delete();
        Cache::flush();
        $this->assertSame($this->firstConfirmedBefore(), $this->firstConfirmed());
        $this->assertNull($this->firstConfirmed());
    }

    public function test_372u_a_null_first_confirmed_is_kept_60_seconds_only(): void
    {
        $this->assertNull($this->firstConfirmed());
        $this->seedFirstConfirms();
        $this->assertNull($this->firstConfirmed()); // still the cached null

        $this->travel(61)->seconds();
        $this->assertSame('2026-10-20 08:00:00', $this->firstConfirmed());
    }

    public function test_372u_the_other_reads_still_scope_per_company(): void
    {
        $this->twoCompanies();
        $this->deactivate();
        $this->seedReplies();
        $this->seedFirstConfirms();
        $rst = app(RealSendTime::class);
        $this->firstConfirmed(); // cached: only the scoped reads are logged below

        foreach ([
            'available' => fn () => $rst->available(),
            'pending' => fn () => $rst->pending(null),
            'unconfirmed' => fn () => $rst->unconfirmed('2026-10-01 00:00:00', '2026-10-27 00:00:00', null),
            'lags' => fn () => $rst->lags('2026-10-01 00:00:00', '2026-10-27 00:00:00', null),
        ] as $read => $call) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Company::as('likha', $call);
            $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
            DB::disableQueryLog();
            $this->assertMatchesRegularExpression('/"?(r\.)?"?page_id"? not in/', $sql, "$read keeps the company scope");
        }
        $this->assertSame([1001], array_keys(Company::as('likha', fn () => $rst->pending(null))));
    }

    public function test_S_368b_4_one_company_reads_every_page_with_todays_sql(): void
    {
        $this->seedReplies();
        DB::enableQueryLog();
        $pending = app(RealSendTime::class)->pending(null);
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertSame([1001, 2001], array_keys($pending));
        $this->assertStringNotContainsString(' not in ', $sql);
        $this->assertStringNotContainsString('page_settings', $sql);
    }
}
