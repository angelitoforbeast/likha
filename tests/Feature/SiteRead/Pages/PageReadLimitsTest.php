<?php

namespace Tests\Feature\SiteRead\Pages;

require_once __DIR__ . '/PageReadTestCase.php';

use App\Models\User;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Services\SiteReads\Pages\Reports\MacroOrdersReport;
use App\Services\SiteReads\Pages\Reports\OrderSummaryReport;
use App\Services\SiteReads\Pages\Reports\PurchasesReport;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Spec 393 S-393.1 caps and time, S-393.2 rate limits. A read's table over its maxRows is cut with meta.capped (the
 * totals stay the site's); a source statement over its cap, or an answer over 1 MiB, is 503 too_large; a read past its
 * time budget is 503 too_slow, and no statement is sent once the time is gone. A read naming site_user counts per person
 * (60 a minute) within the actor's 1,200; a call without site_user keeps today's 60 per address and 30 per actor.
 */
class PageReadLimitsTest extends PageReadTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['site_page_reads.fake-rows' => FakeRowsRead::class, 'site_page_reads.fake-slow' => FakeSlowRead::class,
            'site_page_reads.fake-huge' => FakeHugeRead::class, 'site_page_reads.fake-broken' => FakeBrokenRead::class,
            'site_page_reads.fake-wrong-key' => FakeRowsRead::class]);
    }

    public function test_S_393_1_a_table_over_its_row_cap_is_cut_and_marked_capped_with_the_sites_totals(): void
    {
        $j = $this->okPage($this->pageRead('fake-rows'), 'fake-rows');
        $this->assertSame(['rows' => 2, 'capped' => true], $j['meta']);
        $this->assertSame([['n' => 1], ['n' => 2]], $j['data']['rows']);
        $this->assertSame(['n' => 15], $j['data']['total']);
        // A class registered under a key that isn't its own: unknown.
        $this->assertPageError($this->pageRead('fake-wrong-key'), 404, 'not_found');
    }

    public function test_S_393_1_a_source_statement_over_its_cap_is_refused_never_partial(): void
    {
        foreach ([
            fn () => OrderSummaryReport::build(Carbon::parse('2026-12-10'), Carbon::parse('2026-12-11')->endOfDay(), null, null, 3),
            fn () => PurchasesReport::build('2026-12-10', '2026-12-11', true, null, 3),
            fn () => MacroOrdersReport::build('2026-12-10', '2026-12-11', '', 'name_full', true, null, 1),
        ] as $i => $call) {
            try {
                \App\Support\Company::as('likha', $call);
                $this->fail("call $i: expected too_large");
            } catch (PageReadRefused $e) {
                $this->assertSame('too_large', $e->reason);
            }
        }
        // At the cap exactly: the whole answer.
        $this->assertSame(9, \App\Support\Company::as('likha', fn () => OrderSummaryReport::build(Carbon::parse('2026-12-10'), Carbon::parse('2026-12-11')->endOfDay(), null, null, 9))['totalCounts']['TOTAL']);
    }

    public function test_S_393_1_over_the_time_budget_is_too_slow_and_the_next_statement_is_never_sent(): void
    {
        FakeSlowRead::$sent = 0;
        $this->assertPageError($this->pageRead('fake-slow'), 503, 'too_slow');
        $this->assertSame(1, FakeSlowRead::$sent, 'the statement after the budget ran out was not sent');
        // After the read the hook is quiet: statements run as usual.
        $this->assertSame(1, (int) DB::selectOne('select 1 as one')->one);
    }

    public function test_S_393_1_an_answer_over_one_mib_is_too_large_and_a_failure_is_unavailable(): void
    {
        $this->assertPageError($this->pageRead('fake-huge'), 503, 'too_large');
        $this->assertPageError($this->pageRead('fake-broken'), 503, 'unavailable');
    }

    public function test_S_393_2_reads_naming_a_site_user_count_per_person(): void
    {
        $other = $this->userOf('likha');
        for ($i = 1; $i <= 60; $i++) $this->pageRead('address-search', 'q=ab')->assertOk();
        $this->assertPageError($this->pageRead('address-search', 'q=ab'), 429, 'slow_down');
        // Another person of the bot, on the same address and actor: their own count.
        $this->pageRead('address-search', 'q=ab', ['user' => $other->id])->assertOk();
        // Today's per-address (60) and per-actor (30) counts were not spent by these 62 reads.
        $this->assertSame(0, RateLimiter::attempts('site-read:actor:forbeast:42'));
        $this->assertSame(0, RateLimiter::attempts('site-read:ip:' . sha1('10.0.0.1')));
        $this->travel(61)->seconds();
        $this->pageRead('address-search', 'q=ab')->assertOk();
    }

    public function test_S_393_2_the_actor_has_a_wide_cap_across_its_people_and_its_own_address_bucket(): void
    {
        $other = $this->userOf('likha');
        RateLimiter::increment('site-read:actor:wide:forbeast:42', 60, 1199);
        $this->pageRead('address-search', 'q=ab')->assertOk();
        $this->assertPageError($this->pageRead('address-search', 'q=ab', ['user' => $other->id]), 429, 'slow_down');

        // The address bucket of reads naming a site user: 1,200 a minute.
        RateLimiter::clear('site-read:actor:wide:forbeast:42');
        RateLimiter::increment('site-read:ip:site-user:' . sha1('10.0.0.2'), 60, 1200);
        $this->assertPageError($this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.2']), 429, 'slow_down');
        $this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.3'])->assertOk();
    }

    public function test_S_393_2_naming_site_user_buys_no_extra_tries_without_a_valid_signature(): void
    {
        // 60 tries with a wrong secret from one address: each refused 401; the 61st is 429 before any check.
        for ($i = 1; $i <= 60; $i++) {
            $this->assertPageError($this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.6', 'secret' => 'not-the-secret']), 401, 'refused');
        }
        $this->assertPageError($this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.6', 'secret' => 'not-the-secret']), 429, 'slow_down');
        $this->assertPageError($this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.6']), 429, 'slow_down');
        // Another address is not touched; signed reads there spend nothing of its refusal count.
        for ($i = 1; $i <= 3; $i++) $this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.7'])->assertOk();
        $this->assertSame(0, RateLimiter::attempts('site-read:ip:site-user-refused:' . sha1('10.0.0.7')));
        // A signed read refused after the signature (here: a person of another company) is not a try at the signature.
        $this->assertPageError($this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.7', 'user' => $this->userOf('incepxion')->id]), 403, 'actor');
        $this->assertSame(0, RateLimiter::attempts('site-read:ip:site-user-refused:' . sha1('10.0.0.7')));
        // After the minute: tries again.
        $this->travel(61)->seconds();
        $this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.6'])->assertOk();
    }

    public function test_S_393_1_an_empty_parameter_is_the_parameter_left_out(): void
    {
        $this->assertSame(['2026-12-05', '2026-12-11'], (fn ($d) => [$d['from'], $d['to']])($this->okPage($this->pageRead('macro-orders', 'from=&to=&q=&by='), 'macro-orders')['data']));
        $this->assertSame(['2026-12-12', '2026-12-12', null], (fn ($d) => [$d['start_date'], $d['end_date'], $d['page']])($this->okPage($this->pageRead('order-summary', 'start_date=&end_date=&page='), 'order-summary')['data']));
        $this->assertSame(50, count($this->okPage($this->pageRead('address-search', 'q=abra&limit='), 'address-search')['data']['results']));
        $this->assertPageError($this->pageRead('order-summary', 'start_date=2026-12-10&end_date='), 422, 'filters');
        $this->assertPageError($this->pageRead('order-summary', 'nope='), 422, 'filters');
    }

    public function test_S_393_2_calls_without_site_user_keep_todays_limits_and_dont_block_people(): void
    {
        // Today's address count full: a call without site_user is refused before anything else; a person's read is not.
        RateLimiter::increment('site-read:ip:' . sha1('10.0.0.4'), 60, 60);
        $this->assertPageError($this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.4', 'user' => false]), 429, 'slow_down');
        $this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.4'])->assertOk();
        // Today's actor count full: the same.
        RateLimiter::increment('site-read:actor:forbeast:42', 60, 30);
        $this->assertPageError($this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.5', 'user' => false]), 429, 'slow_down');
        $this->pageRead('address-search', 'q=ab', ['ip' => '10.0.0.5'])->assertOk();
    }
}

final class FakeRowsRead implements PageRead, PageReadLimits
{
    public function key(): string { return 'fake-rows'; }
    public function navPath(): string { return '/encoder/summary'; }
    public function rules(): array { return []; }
    public function maxRows(): int { return 2; }
    public function limitMs(): int { return 4000; }
    public function read(array $params, User $siteUser): array
    {
        return ['rows' => array_map(fn ($n) => ['n' => $n], range(1, 5)), 'total' => ['n' => 15]];
    }
}

final class FakeSlowRead implements PageRead, PageReadLimits
{
    public static int $sent = 0;
    public function key(): string { return 'fake-slow'; }
    public function navPath(): string { return '/encoder/summary'; }
    public function rules(): array { return []; }
    public function maxRows(): int { return 10; }
    public function limitMs(): int { return 60; }
    public function read(array $params, User $siteUser): array
    {
        DB::selectOne('select 1');
        self::$sent++;
        usleep(120000);
        DB::selectOne('select 2');
        self::$sent++;

        return ['rows' => []];
    }
}

final class FakeHugeRead implements PageRead
{
    public function key(): string { return 'fake-huge'; }
    public function navPath(): string { return '/encoder/summary'; }
    public function rules(): array { return []; }
    public function read(array $params, User $siteUser): array
    {
        return ['rows' => [['text' => str_repeat('x', 1100000)]]];
    }
}

final class FakeBrokenRead implements PageRead
{
    public function key(): string { return 'fake-broken'; }
    public function navPath(): string { return '/encoder/summary'; }
    public function rules(): array { return []; }
    public function read(array $params, User $siteUser): array
    {
        throw new \RuntimeException('broken');
    }
}
