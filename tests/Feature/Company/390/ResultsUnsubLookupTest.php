<?php

namespace Tests\Feature\Company\S390;

use App\Services\Chatbot\ChatbotResults;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Chatblast\ChatblastTestCase;
use Tests\Feature\Company\S368b\A\TwoCompanies;

require_once dirname(__DIR__) . '/368b/A/TwoCompanies.php';

/**
 * Spec 390: the unsubscribed column of Results' by-step table reads the sequence replies of the unsubscribers one page at
 * a time (`page_id = ?` and that page's psids), not with the OR'ed company scope over every page. The fixture has two
 * companies (Shop L 1001 and Shop L2 1002 likha, Shop I 2001 and Shop I2 2002 incepxion), an unmapped page 3003, rows
 * with an empty page id, more than one 1000-subscriber chunk per company, subscriptions that left before any reply,
 * replies after the exit, replies older than the 92-day look-back and the same psid on other pages.
 */
class ResultsUnsubLookupTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const RANGE = ['from' => '2026-10-14', 'to' => '2026-10-20'];
    private const SUBS_PER_COMPANY = 1150;

    /** @var array<string, int> */
    private array $seq = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_30_100000_add_results_to_chatbot_replies.php',
        ]]);
        if (!Schema::hasTable('ads_manager_reports')) Schema::create('ads_manager_reports', function ($t) { $t->id(); $t->date('day')->nullable(); $t->string('page_name'); $t->string('campaign_name')->nullable(); $t->string('ad_set_name')->nullable(); $t->string('headline')->nullable(); $t->string('ad_id')->default(''); });
        if (!Schema::hasColumn('from_jnts', 'rts_reason')) Schema::table('from_jnts', fn ($t) => $t->string('rts_reason')->nullable());
        $this->travelTo('2026-10-21 09:00:00');
        $this->twoCompanies();
        $this->pageOf('Shop L2', 'likha');
        $this->pageIdOf('Shop L2', '1002');
        $this->pageOf('Shop I2', 'incepxion');
        $this->pageIdOf('Shop I2', '2002');
        foreach (['SEQ A', 'SEQ B'] as $name) {
            $this->seq[$name] = DB::table('chatbot_sequences')->insertGetId(['name' => $name, 'active' => true, 'exit_on_reply' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->seedUnsubscribers();
    }

    /** A fixed, mixed fixture (seeded random): pages of both companies, an unmapped page and the empty page id. */
    private function seedUnsubscribers(): void
    {
        mt_srand(390);
        $subs = $replies = [];
        $pages = ['likha' => [1001, 1002, ''], 'incepxion' => [2001, 2002], 'none' => [3003]];
        $seqs = array_values($this->seq);
        $psid = 500000;
        foreach ($pages as $co => $ids) {
            $count = $co === 'none' ? 40 : self::SUBS_PER_COMPANY;
            for ($i = 0; $i < $count; $i++) {
                $page = $ids[$i % count($ids)];
                $seq = $seqs[$i % 2];
                $psid++;
                $left = Carbon::parse('2026-10-14 00:00:00')->addMinutes(mt_rand(0, 7 * 24 * 60 - 1));
                $subs[] = ['sequence_id' => $seq, 'page_id' => $page, 'psid' => $psid, 'status' => 'unsubscribed', 'current_step' => 3,
                    'exit_reason' => 'reply', 'created_at' => '2026-07-01 00:00:00', 'updated_at' => $left->toDateTimeString()];
                $kind = $i % 7;
                if ($kind === 0) continue; // never sent anything
                $at = fn (int $minutes) => $left->copy()->addMinutes($minutes)->toDateTimeString();
                if ($kind === 1) { // left before any reply: only replies after the exit
                    $replies[] = [$page, $psid, $seq, 1, $at(5)];
                    continue;
                }
                $steps = mt_rand(1, 5);
                for ($s = 1; $s <= $steps; $s++) $replies[] = [$page, $psid, $seq, $s, $at(-60 * 24 * ($steps - $s + 1) - mt_rand(0, 600))];
                if ($kind === 2) $replies[] = [$page, $psid, $seq, $steps + 1, $at(30)];                     // after the exit: never counts
                if ($kind === 3) $replies[] = [$page, $psid, $seqs[($i + 1) % 2], 4, $at(-10)];              // another sequence
                if ($kind === 4) $replies[] = [$page === 1001 ? 2001 : 1001, $psid, $seq, 5, $at(-5)];       // same psid, another company's page
                if ($kind === 5) $replies[] = [$page === '' ? 1001 : '', $psid, $seq, 5, $at(-5)];            // same psid, the empty page id
                if ($kind === 6) $replies[] = [$page, $psid, $seq, 1, Carbon::parse('2026-07-01 00:00:00')->toDateTimeString()]; // older than the 92-day look-back
            }
        }
        // A subscription that is not unsubscribed, with a reply: never counted.
        $subs[] = ['sequence_id' => $seqs[0], 'page_id' => 1001, 'psid' => 999999, 'status' => 'active', 'current_step' => 2, 'exit_reason' => null,
            'created_at' => '2026-07-01 00:00:00', 'updated_at' => '2026-10-15 00:00:00'];
        $replies[] = [1001, 999999, $seqs[0], 1, '2026-10-14 10:00:00'];

        foreach (array_chunk($subs, 200) as $rows) DB::table('chatbot_sequence_subscriptions')->insert($rows);
        $rows = array_map(fn ($r) => ['page_id' => $r[0], 'psid' => $r[1], 'sequence_id' => $r[2], 'sequence_step' => $r[3], 'sent_at' => $r[4],
            'node_id' => 'n2', 'kind' => 'send', 'status' => 'sent'], $replies);
        foreach (array_chunk($rows, 200) as $chunk) DB::table('chatbot_replies')->insert($chunk);
    }

    /** The lookup before spec 390, kept verbatim: one statement per 1000-subscriber chunk under the OR'ed company scope. */
    private function oldUnsubscribed(): array
    {
        [$start, $end] = (fn (array $f) => $this->bounds($f))->call(app(ChatbotResults::class), ChatbotResults::filters(self::RANGE));
        $key = fn ($seq, $step) => (int) $seq . ':' . (int) $step;
        $unsub = [];
        $subs = Company::scope(DB::table('chatbot_sequence_subscriptions'), 'page_id', null, 'id')->where('status', 'unsubscribed')->where('updated_at', '>=', $start)->where('updated_at', '<', $end)
            ->limit(50000)->get(['sequence_id', 'page_id', 'psid', 'updated_at']);
        foreach ($subs->chunk(1000) as $chunk) {
            $sent = Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->whereIn('psid', $chunk->pluck('psid')->unique()->values()->all())->whereNotNull('sequence_id')
                ->where('sent_at', '>=', $start->copy()->subDays(ChatbotResults::MAX_DAYS))->where('sent_at', '<', $end)
                ->orderBy('sent_at')->get(['page_id', 'psid', 'sequence_id', 'sequence_step', 'sent_at'])
                ->groupBy(fn ($r) => $r->page_id . ':' . $r->psid . ':' . $r->sequence_id);
            foreach ($chunk as $s) {
                $last = ($sent[$s->page_id . ':' . $s->psid . ':' . $s->sequence_id] ?? collect())->filter(fn ($r) => (string) $r->sent_at <= (string) $s->updated_at)->last();
                if ($last) $unsub[$key($last->sequence_id, $last->sequence_step)] = ($unsub[$key($last->sequence_id, $last->sequence_step)] ?? 0) + 1;
            }
        }
        ksort($unsub);

        return $unsub;
    }

    /** @return array<string, int> seq:step => unsubscribed, from the by-step table of a report */
    private static function unsubOf(array $report): array
    {
        $out = [];
        foreach ($report['by_step'] as $r) if ($r['unsubscribed'] > 0) $out[$r['sequence_id'] . ':' . $r['step']] = $r['unsubscribed'];
        ksort($out);

        return $out;
    }

    private function report(): array
    {
        return app(ChatbotResults::class)->report(ChatbotResults::filters(self::RANGE));
    }

    /** @return list<array{query: string, bindings: array}> the unsubscribed lookups the report ran */
    private function lookups(callable $run): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return array_values(array_filter($log, fn ($q) => str_contains($q['query'], 'from "chatbot_replies"') && str_contains($q['query'], '"sequence_id" is not null')));
    }

    public function test_S_390_1_old_and_new_lookups_count_the_same_unsubscribers(): void
    {
        foreach (['likha', 'incepxion'] as $co) {
            $old = Company::as($co, fn () => $this->oldUnsubscribed());
            $new = Company::as($co, fn () => self::unsubOf($this->report()));
            $this->assertNotSame([], $old, $co . ': the fixture must count something');
            $this->assertSame($old, $new, $co);
        }
        // The fixture is what the story asks: more than one 1000-subscriber chunk per company, and the counts differ by company.
        $this->assertGreaterThan(1000, Company::as('likha', fn () => Company::scope(DB::table('chatbot_sequence_subscriptions'), 'page_id', null, 'id')->where('status', 'unsubscribed')->count()));
        $this->assertGreaterThan(1000, Company::as('incepxion', fn () => Company::scope(DB::table('chatbot_sequence_subscriptions'), 'page_id', null, 'id')->where('status', 'unsubscribed')->count()));
        $this->assertNotSame(Company::as('likha', fn () => $this->oldUnsubscribed()), Company::as('incepxion', fn () => $this->oldUnsubscribed()));
    }

    public function test_S_390_1_one_company_server_counts_the_same_as_before(): void
    {
        $this->deactivate();
        $old = $this->oldUnsubscribed();
        $this->assertNotSame([], $old);
        $this->assertSame($old, self::unsubOf($this->report()));
    }

    public function test_S_390_2_each_statement_is_one_page_and_its_psids_never_an_or_on_page_id(): void
    {
        foreach (['likha' => ['1001', '1002', ''], 'incepxion' => ['2001', '2002']] as $co => $own) {
            $lookups = $this->lookups(fn () => Company::as($co, fn () => $this->report()));
            $this->assertNotEmpty($lookups, $co);
            $pages = [];
            foreach ($lookups as $q) {
                $sql = $q['query'];
                $this->assertStringContainsString('where "page_id" = ? and "psid" in (', $sql, $co);
                $this->assertStringNotContainsString(' or ', strtolower($sql), $co);
                $this->assertSame(1, substr_count((string) strstr($sql, ' where '), '"page_id"'), $co . ': page_id is named once in the where');
                $pages[] = (string) $q['bindings'][0];
                $psids = count($q['bindings']) - 3; // page id, then the psids, then the two sent_at bounds
                $this->assertGreaterThan(0, $psids);
                $this->assertLessThanOrEqual(1000, $psids, $co . ': a bounded psid list');
            }
            $pages = array_values(array_unique($pages));
            sort($pages);
            $expect = $own;
            sort($expect);
            $this->assertSame($expect, $pages, $co . ': only the company\'s own pages are read');
        }
    }

    public function test_S_390_2_another_company_page_reads_nothing(): void
    {
        $onePage = fn (string $id) => (fn () => self::onePage(DB::table('chatbot_replies'), $id))->call(app(ChatbotResults::class));
        $count = fn (string $co, string $id) => Company::as($co, fn () => $onePage($id)->whereNotNull('sequence_id')->count());

        $this->assertGreaterThan(0, $count('likha', '1001'));
        $this->assertSame(0, $count('likha', '2001'));
        $this->assertSame(0, $count('likha', '3003'), 'an unmapped page belongs to no company while two are active');
        $this->assertGreaterThan(0, $count('incepxion', '2001'));
        $this->assertSame(0, $count('incepxion', '1001'));
        $this->assertSame(0, $count('incepxion', ''));
        // The guard is Company::scope's own rule: for each page id it keeps exactly the rows scope() keeps.
        foreach (['likha', 'incepxion'] as $co) {
            foreach (['1001', '1002', '2001', '2002', '3003', ''] as $id) {
                $scoped = Company::as($co, fn () => Company::scope(DB::table('chatbot_replies'), 'page_id', null, 'id')->where('page_id', $id)->count());
                $this->assertSame($scoped, $count($co, $id) + Company::as($co, fn () => $onePage($id)->whereNull('sequence_id')->count()), "{$co} {$id}");
            }
        }
        $this->deactivate();
        $this->assertGreaterThan(0, $count('likha', '3003'), 'one company: an unmapped page is the default company\'s, as scope() keeps it');
        $this->assertSame(0, $count('likha', '2001'), 'a page of the inactive company stays out, as scope() keeps it out');
    }

    public function test_S_390_3_the_warm_builds_both_company_copies_on_chunked_fixtures(): void
    {
        $r = app(ChatbotResults::class)->warm();

        $this->assertSame(['default', 'incepxion default'], array_column($r['built'], 0));
        $this->assertSame([], $r['failed']);
        $default = ChatbotResults::request([]);
        foreach (['likha', 'incepxion'] as $co) {
            $copy = Company::as($co, fn () => app(ChatbotResults::class)->stored($default));
            $this->assertIsArray($copy, $co);
            $this->assertNotSame([], self::unsubOf($copy['out']), $co);
        }
    }
}
