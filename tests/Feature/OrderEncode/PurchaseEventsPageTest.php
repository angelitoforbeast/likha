<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendPurchaseEvent;
use App\Models\PageSetting;
use App\Services\OrderEncode\PurchaseEvents;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/** Spec 327: ang panel (S-327.6.1, 6.3), ang setting ng page, at walang datos ng customer o secret saanman (6.2). */
class PurchaseEventsPageTest extends PurchaseEventsTestCase
{
    private const URL = '/order-encode/purchase-events';

    private int $id = 100000;

    /** Ang failed_at ay ang event_time kapag hindi sinabi (para sa mga estadong problema). */
    private function row(array $over = []): void
    {
        if (str_starts_with($over['state'] ?? '', 'failed')) $over += ['failed_at' => $over['event_time'] ?? now()->getTimestamp()];
        DB::table(PurchaseEvents::TABLE)->insert($over + ['macro_output_id' => ++$this->id, 'page_id' => self::PAGE_ID, 'page_name' => self::PAGE, 'value' => '998.00',
            'event_time' => now()->getTimestamp(), 'state' => 'sent', 'attempts' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function manila(string $time): int
    {
        return Carbon::parse($time, 'Asia/Manila')->getTimestamp();
    }

    // ---- S-327.6.1 ----

    public function test_s_327_6_1_the_panel_shows_the_switches_the_counts_by_manila_day_the_oldest_wait_and_the_problems(): void
    {
        $this->secondPage();
        $this->turn('off', 'Page Tres');
        $this->row(['event_time' => $this->manila('2026-10-23 00:00:00')]); // ang unang segundo ng araw ng Manila
        $this->row(['event_time' => $this->manila('2026-10-22 23:59:59')]);
        $this->row(['event_time' => $this->manila('2026-10-17 00:00:00')]); // ang unang segundo ng huling 7 araw
        $this->row(['event_time' => $this->manila('2026-10-16 23:59:59')]); // labas na
        $this->row(['state' => 'waiting', 'event_time' => now()->getTimestamp() - 7500]);
        $this->row(['state' => 'paused', 'event_time' => now()->getTimestamp() - 60]);
        $this->row(['state' => 'failed:setup', 'error_code' => 'meta_permission', 'event_time' => $this->manila('2026-10-23 09:30:00'), 'failed_at' => $this->manila('2026-10-23 09:31:00')]);
        $this->row(['state' => 'failed:setup', 'error_code' => 'meta_permission', 'event_time' => $this->manila('2026-10-22 08:00:00'), 'failed_at' => $this->manila('2026-10-23 10:05:00')]);
        $this->row(['state' => 'failed', 'error_code' => 'page_not_found', 'page_id' => '2002', 'event_time' => $this->manila('2026-10-21 08:00:00')]);
        $this->row(['state' => 'skipped:off']);

        $r = $this->actingAs($this->user())->get(self::URL)->assertOk();
        $p = $r->viewData('panel');
        $this->assertSame(['2026-01-01 00:00', 2], [$p['since'], $p['pages_on']]);
        $this->assertSame(['today' => 1, 'week' => 3], $p['counts']['sent']);
        $this->assertSame(['today' => 1, 'week' => 2], $p['counts']['failed:setup']);
        $this->assertSame(7500, $p['oldest_wait']);
        $this->assertSame([
            ['page' => 'Page Uno', 'cause' => 'Meta refused: the app has no permission for this page', 'count' => 2, 'last' => '2026-10-23 10:05'],
            ['page' => 'Page Dos', 'cause' => 'The gateway does not know this page', 'count' => 1, 'last' => '2026-10-21 08:00'],
        ], $p['problems']);
        $r->assertSee('Purchase events')->assertSee('Sending since 2026-01-01 00:00')->assertSee('2 h 5 min')->assertSee('Page Dos');
        // Basa lang: walang form o button sa panel mismo (ang layout ng site ay may sarili).
        $this->assertDoesNotMatchRegularExpression('/<(form|button|input|select)\b/', (string) file_get_contents(resource_path('views/order-encode/purchase-events.blade.php')));
    }

    public function test_s_327_6_1_an_empty_panel_and_a_site_that_is_off(): void
    {
        config(['purchase_events.since' => '']);
        $this->actingAs($this->user())->get(self::URL)->assertOk()->assertSee('Sending is off')->assertSee('No orders in these days.')
            ->assertSee('No problems in the last 7 days.')->assertSee('None waiting');
    }

    public function test_s_327_6_1_long_and_hostile_page_names_are_escaped_and_at_most_50_lines_are_shown(): void
    {
        $name = '<script>alert(1)</script>' . str_repeat('Mahaba ', 30);
        $this->setting('botcake', 'page_id', '3003', false, $name);
        $this->row(['state' => 'failed', 'error_code' => 'http_422', 'page_id' => '3003', 'event_time' => now()->getTimestamp() + 1]);
        for ($i = 0; $i < 60; $i++) $this->row(['state' => 'failed', 'error_code' => 'http_422', 'page_id' => (string) (5000 + $i)]);

        $r = $this->actingAs($this->user())->get(self::URL)->assertOk();
        $this->assertCount(50, $r->viewData('panel')['problems']);
        $r->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee('break-words', false);
        $this->assertStringContainsString('Unknown page', json_encode($r->viewData('panel')['problems']), 'a page id is never shown');
    }

    public function test_s_327_6_1_other_users_get_the_same_answer_as_on_the_telesms_page(): void
    {
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_28_100000_create_macro_output_telesms_table.php']]);
        $status = fn (string $url) => $this->get($url)->getStatusCode();
        $this->assertSame([$status('/order-encode/telesms')], [$status(self::URL)], 'a guest');

        $this->actingAs($this->user('Encoder', 'encoder@example.test'));
        $this->assertSame([404, 404], [$status(self::URL), $status('/order-encode/telesms')]);

        $this->actingAs($this->user('CEO', 'boss@example.test'));
        $this->assertSame([200, 200], [$status(self::URL), $status('/order-encode/telesms')]);
        $this->get('/order-encode/telesms')->assertSee(route('order-encode.purchase-events'));
        $this->post(self::URL)->assertStatus(405);

        Schema::drop(PurchaseEvents::TABLE);
        Cache::flush();
        $this->assertSame([404, 200], [$status(self::URL), $status('/order-encode/telesms')], 'no table yet');
        $this->get('/order-encode/telesms')->assertOk();
    }

    public function test_s_327_6_1_the_page_switch_takes_only_on_or_off_and_keeps_its_history(): void
    {
        $this->actingAs($this->user());
        $cell = fn (string $value, string $key = 'purchase_events') => $this->postJson('/chatblast/page-settings/cell', ['page_name' => 'Page Dos', 'provider' => 'meta', 'key' => $key, 'value' => $value]);

        $cell('yes')->assertStatus(422)->assertJsonPath('error', 'meta.purchase_events is on or off.');
        $cell('on', 'token')->assertStatus(422)->assertJsonPath('error', 'meta takes only: purchase_events.');
        $cell('on')->assertOk();
        $this->assertTrue(app(PurchaseEvents::class)->on('Page Dos'));
        $cell('off')->assertOk();
        $this->assertFalse(app(PurchaseEvents::class)->on('Page Dos'));
        $this->assertFalse(app(PurchaseEvents::class)->on(''));
        $this->assertSame(2, PageSetting::where('page_name', 'Page Dos')->where('provider', 'meta')->count());
    }

    // ---- S-327.6.2 ----

    public function test_s_327_6_2_no_customer_data_secret_or_answer_text_is_kept_or_shown_anywhere(): void
    {
        $psid = '98765432109876543';
        $secrets = [$psid, 'fbp_SENTINELKEY', 'SENTINEL-NAME', 'SENTINEL-PHONE', 'SENTINEL-ADDRESS', 'SENTINEL-META-TEXT', 'SENTINEL-BODY', 'SENTINEL-EXCEPTION', 'SENTINEL-TRACE'];
        $logs = '';
        Log::listen(function ($m) use (&$logs) {
            $logs .= $m->message . json_encode($m->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
            foreach ($m->context as $c) if ($c instanceof \Throwable) $logs .= (string) $c;
        });
        $this->setting('forbeast', 'token', 'fbp_SENTINELKEY', true);
        $leak = fn (Request $r) => 'SENTINEL-EXCEPTION ' . $r->header('Authorization')[0] . ' ' . $r->body();
        $setup = self::meta(200);
        $this->answers = [
            [200, 'SENTINEL-BODY ' . $psid], [422, ['error' => ['code' => 'fbp_SENTINELKEY', 'message' => 'SENTINEL-BODY']]],
            [502, $setup[1] + ['psid' => $psid, 'error' => ['code' => 'fbp_SENTINELKEY', 'message' => 'SENTINEL-BODY']]],
            fn (Request $r) => throw new ConnectionException($leak($r)), fn (Request $r) => throw new \RuntimeException($leak($r)),
            [404, ['error' => ['code' => 'fbp_SENTINELKEY', 'message' => 'SENTINEL-BODY']]], $setup, $setup,
        ];
        $order = ['botcake_psid' => $psid, 'FULL NAME' => 'SENTINEL-NAME', 'fb_name' => 'SENTINEL-NAME', 'PHONE NUMBER' => 'SENTINEL-PHONE', 'ADDRESS' => 'SENTINEL-ADDRESS'];
        for ($i = 0; $i < 9; $i++) {
            $this->unhold();
            $this->send($this->newOrder($order));
        }
        $this->assertCount(8, $this->seen, 'the ninth found the page paused');

        \App\Models\BotcakeChat::forgetPageMap();
        $alerts = PurchaseEvents::alerts();
        $this->assertCount(1, $alerts);
        app(\App\Services\Chatbot\ProblemsPanel::class)->warm();
        $banner = app(\App\Services\Chatbot\ProblemsPanel::class)->panel();

        // Ang pumalyang database at cache habang nagpapadala.
        $bad = $this->newOrder($order);
        Cache::forget(PurchaseEvents::pauseKey(self::PAGE_ID));
        $this->answers = [function () use ($psid) {
            DB::table('wala_' . 'SENTINEL-TRACE')->where('psid', $psid)->get();
        }];
        $this->send($bad);
        $job = new SendPurchaseEvent((int) $bad->id);
        $payloads = serialize(Queue::pushed(SendPurchaseEvent::class)->all()) . serialize($job);
        $page = $this->actingAs($this->user())->get(self::URL)->assertOk()->getContent();

        $all = ['table' => json_encode(DB::table(PurchaseEvents::TABLE)->get()), 'logs' => $logs, 'payloads' => $payloads, 'page' => $page,
            'alerts' => json_encode($alerts) . json_encode($banner)];
        $this->assertStringContainsString('Purchase events paused', $all['alerts']);
        foreach ($all as $where => $text) {
            foreach ($secrets as $s) $this->assertStringNotContainsString($s, (string) $text, $where);
        }
        $this->assertSame(['macro_output_id', 'page_id', 'page_name', 'value', 'event_time', 'state', 'next_at', 'attempts', 'target', 'http_status', 'error_code',
            'meta_code', 'meta_subcode', 'failed_at', 'again_at', 'trial_at', 'sent_at', 'created_at', 'updated_at'], Schema::getColumnListing(PurchaseEvents::TABLE));
    }

    public function test_s_327_6_2_a_fault_is_reported_by_its_place_and_class_only(): void
    {
        $handler = \Mockery::spy(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        $this->app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, $handler);
        $this->app->bind(PurchaseEvents::class, fn () => throw new \LogicException('SENTINEL psid 7001'));
        $this->newOrder();
        $this->app->bind(PurchaseEvents::class);

        $handler->shouldHaveReceived('report')->withArgs(fn (\Throwable $e) => $e->getMessage() === 'Purchase event: queue failed (LogicException)' && $e->getPrevious() === null)->once();
    }

    // ---- S-327.6.3 ----

    /**
     * Ang mga query ng panel at ng sweep, sa PURCHASE_EVENTS_ROWS na gawa-gawang row (20,000; ang sukat sa result ay 500,000),
     * 30 araw, 100 page. Ang plan ay sa SQLite ng test.
     */
    public function test_s_327_6_3_the_queries_use_their_indexes_and_stay_limited(): void
    {
        $total = max(1000, (int) (getenv('PURCHASE_EVENTS_ROWS') ?: 20000));
        $now = now()->getTimestamp();
        $states = ['sent', 'sent', 'sent', 'sent', 'sent', 'failed', 'failed:setup', 'skipped:off', 'waiting', 'paused'];
        DB::transaction(function () use ($total, $now, $states) {
            foreach (array_chunk(range(1, $total), 500) as $chunk) {
                DB::table(PurchaseEvents::TABLE)->insert(array_map(function (int $i) use ($total, $now, $states) {
                    $at = $now - intdiv(($total - $i) * 30 * 86400, $total);
                    $state = $at < $now - 6 * 86400 && in_array($states[$i % 10], ['waiting', 'paused'], true) ? 'sent' : $states[$i % 10];

                    return ['macro_output_id' => 1000000 + $i, 'page_id' => (string) (10000 + intdiv($i, 10) % 100), 'page_name' => self::PAGE, 'value' => '998.00', 'event_time' => $at, 'state' => $state,
                        'next_at' => in_array($state, ['waiting', 'paused'], true) ? $at + 6 * 86400 + 1 : null, 'attempts' => 1,
                        'error_code' => str_starts_with($state, 'failed') ? 'http_404' : null, 'failed_at' => str_starts_with($state, 'failed') ? $at + 60 : null];
                }, $chunk));
            }
        });
        // Isang page na naka-off (ang order nito ay sa page na walang setting): ang select ng sweep para rito ay kasama sa sukat.
        $first = DB::table(PurchaseEvents::TABLE)->where('state', 'waiting')->min('macro_output_id');
        DB::table(PurchaseEvents::TABLE)->where('macro_output_id', $first)->update(['page_name' => 'Page Off']);
        DB::table('macro_output')->insert(['id' => $first, 'PAGE' => 'Page Off']);
        Cache::put(PurchaseEvents::pauseKey('10050'), $now - 1, 600); // isang page na tapos na ang pause: ang tingin kung may subok na
        DB::statement('ANALYZE');

        DB::flushQueryLog();
        DB::enableQueryLog();
        PurchaseEvents::panel();
        PurchaseEvents::alerts();
        $this->assertGreaterThan(0, app(PurchaseEvents::class)->sweep()['off']);
        config(['purchase_events.since' => '']);
        app(PurchaseEvents::class)->sweep();
        DB::disableQueryLog();
        $selects = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_starts_with($q['query'], 'select') && str_contains($q['query'], 'from "' . PurchaseEvents::TABLE . '"')));
        $this->assertGreaterThanOrEqual(12, count($selects));
        foreach ($selects as $q) {
            $plan = collect(DB::select('EXPLAIN QUERY PLAN ' . $q['query'], $q['bindings']))->pluck('detail')->implode('; ');
            $this->assertMatchesRegularExpression('/USING (COVERING )?INDEX macro_output_purchase/', $plan, $q['query']);
            $this->assertDoesNotMatchRegularExpression('/SCAN ' . PurchaseEvents::TABLE . '(?! USING)/', $plan, $q['query']);
            $times = [];
            for ($i = 0; $i < 5; $i++) {
                $start = hrtime(true);
                DB::select($q['query'], $q['bindings']);
                $times[] = (hrtime(true) - $start) / 1e9;
            }
            if (getenv('PURCHASE_EVENTS_ROWS')) {
                $over = fn (int $s) => count(array_filter($times, fn ($t) => $t > $s));
                fwrite(STDERR, sprintf("\n%s\n  %s\n  avg %.4f s, max %.4f s, over 10/30/60 s: %d/%d/%d\n", $q['query'], $plan, array_sum($times) / 5, max($times), $over(10), $over(30), $over(60)));
            }
            $this->assertLessThan(10, max($times));
        }
    }

    public function test_s_327_6_3_the_numbers_are_kept_for_60_seconds(): void
    {
        $this->actingAs($this->user());
        $today = fn () => $this->get(self::URL)->assertOk()->viewData('panel')['counts']['sent']['today'] ?? 0;
        $this->assertSame(0, $today());
        $this->row();
        $this->at(59);
        $this->assertSame(0, $today());
        $this->at(61);
        $this->assertSame(1, $today());
    }
}
