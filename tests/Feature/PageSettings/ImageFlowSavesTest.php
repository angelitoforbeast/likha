<?php

namespace Tests\Feature\PageSettings;

use App\Jobs\CheckImageFlow;
use App\Models\PageSetting;
use App\Services\Chatbot\ChatbotPageCheck;
use App\Services\Chatbot\ImageFlow;
use App\Services\PageSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 333 S-333.4 to S-333.6: an image-flow check with the same result saves nothing, a page with failed image flows is
 * re-checked at most once every 15 minutes, and the page check's prints are the same. Botcake is faked.
 */
class ImageFlowSavesTest extends ChatblastTestCase
{
    private array $flows = [['id' => 501, 'name' => 'SEND IMAGE']];

    private string $fieldId = '77';

    private string $status = 'published';

    private int $http = 200;

    private int $asked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_10_20_100000_create_botcake_chats_table.php',
            'database/migrations/2026_10_23_100000_create_chatbot_tables.php',
            'database/migrations/2026_10_24_100000_add_draft_to_chatbot_flows.php',
            'database/migrations/2026_10_24_100100_create_chatbot_events_and_reply_user.php',
            'database/migrations/2026_10_25_100000_create_chatbot_waits_table.php',
            'database/migrations/2026_10_26_100000_create_chatbot_sequence_tables.php',
            'database/migrations/2026_10_28_100000_create_chatbot_ai_requests_table.php',
            'database/migrations/2026_10_29_100000_create_botcake_send_requests_table.php',
        ]]);
        $this->travelTo('2026-11-30 09:00:00');
        $this->page('Page Uno', '1001');
        $this->page('Page Dos', '1002');
        Http::fake(function (Request $r) {
            $last = basename((string) parse_url($r->url(), PHP_URL_PATH));
            $this->asked++;
            if ($this->http !== 200) {
                return Http::response(['message' => 'down'], $this->http);
            }

            return match ($last) {
                'custom_fields' => Http::response(['success' => true, 'data' => [['id' => (int) $this->fieldId, 'name' => 'image_url']]]),
                'flows' => Http::response(['success' => true, 'data' => ['flows' => $this->flows, 'folders' => []]]),
                'content' => Http::response(['success' => true, 'data' => ['status' => $this->status,
                    'blocks' => [['cards' => [['plugin_id' => 'image', 'config' => ['url' => '{{'.$this->fieldId.'//image_url}}']]]]]]]),
                default => Http::response(['success' => true]),
            };
        });
        $this->actingAs($this->user());
    }

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function flow(): ImageFlow
    {
        return app(ImageFlow::class);
    }

    /** A new request or job: the memo is gone, the cache stays. */
    private function nextRequest(): void
    {
        app()->forgetScopedInstances();
        app()->forgetInstance(ImageFlow::class);
    }

    private function rows(string $page = 'Page Uno'): int
    {
        return DB::table('page_settings')->where('page_name', $page)->where('key', ImageFlow::CHECK_KEY)->count();
    }

    private function stored(string $page = 'Page Uno'): array
    {
        return json_decode((string) DB::table('page_settings')->where('page_name', $page)->where('key', ImageFlow::CHECK_KEY)->where('active', true)->value('value'), true);
    }

    private function badgeAt(string $page = 'Page Uno'): ?string
    {
        $this->nextRequest();

        return collect($this->getJson('/chatbot/data')->assertOk()->json('rows'))->keyBy('page')[$page]['image_flow']['at'] ?? null;
    }

    // ---- S-333.4 ----

    public function test_s_333_4_1_ten_checks_with_the_same_result_save_nothing_and_the_screens_show_the_newest_time(): void
    {
        $this->assertSame('checked', $this->flow()->run('Page Uno')['status']);
        $this->assertSame('2026-11-30 09:00:00', $this->stored()['at']);
        $this->assertSame('2026-11-30 09:00:00', $this->badgeAt());

        $this->nextRequest();
        $this->settings()->get('Page Uno', 'botcake', 'page_id'); // the settings cache is warm
        $cached = Cache::get(PageSettings::cacheKey('Page Uno'));
        $gen = Cache::get(PageSettings::genKey('Page Uno'));
        $this->assertNotNull($cached);
        $before = [$this->rows(), PageSetting::max('id'), app(ChatbotPageCheck::class)->prints('Page Uno')];

        for ($i = 1; $i <= 10; $i++) {
            $this->travel(1)->minutes();
            $this->nextRequest();
            $r = $this->flow()->run('Page Uno');
            $this->assertSame(['checked', true, []], [$r['status'], $r['ok'], $r['reasons']]);
            $this->assertSame('2026-11-30 09:'.sprintf('%02d', $i).':00', $r['check']['at'], 'the caller gets this check');
            $this->assertInstanceOf(PageSetting::class, $r['row']);
        }

        $this->assertSame($before, [$this->rows(), PageSetting::max('id'), app(ChatbotPageCheck::class)->prints('Page Uno')]);
        $this->assertSame($cached, Cache::get(PageSettings::cacheKey('Page Uno')), 'the settings cache is untouched');
        $this->assertSame($gen, Cache::get(PageSettings::genKey('Page Uno')));
        $this->assertSame('2026-11-30 09:00:00', $this->stored()['at'], 'the stored time stays');

        $this->assertSame('2026-11-30 09:10:00', $this->badgeAt(), 'the pages list');
        $html = $this->get('/chatblast/page-settings')->assertOk()->getContent();
        $this->assertStringContainsString('"checked":"2026-11-30 09:10:00"', html_entity_decode($html), 'the page settings grid');
        $this->assertStringContainsString("'Image checked ' + (r.cells[IMAGE_KEY].checked || c.error_at || c.at)", $html);

        $this->travel(5)->minutes();
        $res = $this->postJson('/chatblast/page-settings/image-check', ['page_name' => 'Page Uno'])->assertOk();
        $this->assertSame('2026-11-30 09:15:00', $res->json('cell.checked'), 'Check again');
        $this->assertNull($this->badgeAt('Page Dos'), 'a page that was never checked has no badge');
        $this->assertSame($before[0], $this->rows());
    }

    public function test_s_333_4_1_ten_failed_checks_with_the_same_error_save_one_row(): void
    {
        $this->flow()->run('Page Uno');
        $this->http = 500;
        $this->travel(1)->minutes();
        $this->flow()->run('Page Uno');
        $this->assertSame(2, $this->rows());

        foreach (range(1, 9) as $i) {
            $this->travel(1)->minutes();
            $this->nextRequest();
            $this->assertSame('error', $this->flow()->run('Page Uno')['status']);
        }
        $this->assertSame(2, $this->rows());
        $this->assertSame('2026-11-30 09:01:00', $this->stored()['error_at']);
        $this->assertSame('2026-11-30 09:10:00', $this->badgeAt());
    }

    public function test_s_333_4_2_each_real_change_is_saved_once(): void
    {
        $saved = 0;
        $step = function (string $what, \Closure $change, array $expect) use (&$saved) {
            $change();
            foreach ([1, 2] as $try) {
                $this->travel(1)->minutes();
                $this->nextRequest();
                $this->flow()->run('Page Uno');
            }
            $this->assertSame(++$saved, $this->rows(), $what);
            $this->assertSame($expect, array_intersect_key($this->stored(), $expect), $what);
            $this->assertSame(1, $this->settings()->pageQuery('Page Uno')->where('key', ImageFlow::CHECK_KEY)->where('active', true)->count());
        };

        $step('the first check', fn () => null, ['ok' => true, 'flow_id' => '501', 'field_id' => '77', 'reasons' => []]);
        $step('flow_id', fn () => $this->flows = [['id' => 502, 'name' => 'SEND IMAGE']], ['ok' => true, 'flow_id' => '502']);
        $step('field_id', fn () => $this->fieldId = '78', ['ok' => true, 'field_id' => '78']);
        $step('ok and reasons', fn () => $this->status = 'draft', ['ok' => false, 'reasons' => ['SEND IMAGE is not published']]);
        $step('other reasons', fn () => $this->flows = [], ['ok' => false, 'reasons' => ['No flow named SEND IMAGE']]);
        $step('a new error', fn () => $this->http = 500, ['ok' => false, 'error' => 'Botcake: HTTP 500']);
        $step('a different error', fn () => $this->http = 503, ['error' => 'Botcake: HTTP 503']);
        $step('the error went away', fn () => $this->http = 200, ['ok' => false, 'reasons' => ['No flow named SEND IMAGE']]);
        $this->assertArrayNotHasKey('error', $this->stored());
    }

    public function test_s_333_4_2_the_order_of_the_json_keys_alone_is_not_a_change(): void
    {
        $this->flow()->run('Page Uno');
        $value = json_encode(['reasons' => [], 'at' => '2026-11-01 01:00:00', 'field_id' => '77', 'ok' => true, 'flow_id' => '501']);
        PageSetting::where('key', ImageFlow::CHECK_KEY)->where('active', true)->first()->update(['value' => $value]);
        $this->nextRequest();

        $this->flow()->run('Page Uno');

        $this->assertSame(1, $this->rows());
    }

    public function test_s_333_4_2_a_stored_value_that_is_not_the_same_json_or_is_there_twice_is_written_again(): void
    {
        $this->flow()->run('Page Uno');
        PageSetting::where('key', ImageFlow::CHECK_KEY)->where('active', true)->first()->update(['value' => 'not json']);
        $this->nextRequest();
        $this->flow()->run('Page Uno');
        $this->assertTrue($this->stored()['ok']);
        $this->assertSame(2, $this->rows());

        DB::table('page_settings')->where('key', ImageFlow::CHECK_KEY)->update(['active' => true]);
        $this->nextRequest();
        $this->flow()->run('Page Uno');
        $this->assertSame(1, $this->settings()->pageQuery('Page Uno')->where('key', ImageFlow::CHECK_KEY)->where('active', true)->count(), 'two active rows become one, as before');
    }

    public function test_s_333_4_3_mark_failed_saves_at_once_and_the_next_good_check_saves_the_recovery(): void
    {
        $this->flow()->run('Page Uno');
        $this->travel(1)->minutes();

        $this->flow()->markFailed('Page Uno', 'SEND IMAGE was not sent (HTTP 400: Flow not found)');
        $this->assertSame([false, '501', '77', '2026-11-30 09:01:00'], [$this->stored()['ok'], $this->stored()['flow_id'], $this->stored()['field_id'], $this->stored()['at']]);
        $this->nextRequest();
        $this->assertNull(ImageFlow::forSend('Page Uno', [['type' => 'image', 'url' => 'https://img.example.test/a.jpg']]));

        $this->travel(1)->minutes();
        $this->flow()->run('Page Uno');
        $this->assertTrue($this->stored()['ok']);
        $this->assertSame(3, $this->rows());
        $this->nextRequest();
        $this->assertSame(['flow_id' => '501', 'field_id' => '77'], ImageFlow::forSend('Page Uno', [['type' => 'image', 'url' => 'https://img.example.test/a.jpg']]));
    }

    public function test_s_333_4_3_a_recovery_is_saved_even_when_this_process_still_remembers_the_old_good_result(): void
    {
        $this->flow()->run('Page Uno');
        $flow = $this->flow();
        $this->assertTrue($flow->check('Page Uno')['ok'], 'this process has the good result in its memo');
        // Another process marks the page failed: this process's memo keeps the old result for up to 2 s.
        $other = new PageSettings;
        $memo = new \ReflectionProperty(PageSettings::class, 'memo');
        $kept = $memo->getValue($this->settings());
        (new ImageFlow($other, app(\App\Services\BotcakeClient::class)))->markFailed('Page Uno', 'Flow not found');
        $memo->setValue($this->settings(), $kept);
        $this->assertTrue($flow->check('Page Uno')['ok'], 'the memo is old on purpose');

        $flow->run('Page Uno');

        $this->assertTrue($this->stored()['ok'], 'compared with the database, not with the memo');
        $this->assertSame(3, $this->rows());
    }

    public function test_s_333_4_4_a_lost_check_time_shows_the_stored_time_and_sending_is_the_same(): void
    {
        $this->flow()->run('Page Uno');
        $this->travel(3)->minutes();
        $this->nextRequest();
        $this->flow()->run('Page Uno');
        $this->assertSame('2026-11-30 09:03:00', $this->badgeAt());
        $image = [['type' => 'image', 'url' => 'https://img.example.test/a.jpg']];
        $send = ImageFlow::forSend('Page Uno', $image);
        $this->assertSame(['flow_id' => '501', 'field_id' => '77'], $send);

        Cache::flush();

        $this->assertSame('2026-11-30 09:00:00', $this->badgeAt());
        $this->get('/chatblast/page-settings')->assertOk()->assertDontSee('2026-11-30 09:03:00');
        $this->assertSame($send, ImageFlow::forSend('Page Uno', $image));
        $this->assertSame('checked', $this->flow()->run('Page Uno')['status']);
        $this->assertSame(1, $this->rows());
    }

    public function test_s_333_4_4_an_older_cached_time_never_hides_a_newer_stored_time(): void
    {
        $json = json_encode(['ok' => true, 'flow_id' => '1', 'field_id' => '2', 'reasons' => [], 'at' => '2026-11-30 09:00:00']);
        $this->assertSame('2026-11-30 09:00:00', ImageFlow::badge($json, '2026-11-29 09:00:00')['at']);
        $this->assertSame('2026-11-30 10:00:00', ImageFlow::badge($json, '2026-11-30 10:00:00')['at']);
        $this->assertSame('2026-11-30 09:00:00', ImageFlow::badge($json)['at']);
        $this->assertNull(ImageFlow::badge(null, '2026-11-30 10:00:00'), 'no stored check, no badge');
    }

    // ---- S-333.5 ----

    /** One failed image flow on the page, as the send records it. */
    private function failImage(string $page): void
    {
        ImageFlow::after($page, ['status' => 'sent', 'messages' => [], 'flow_failed' => true, 'flow_gone' => null]);
    }

    /** What the worker does with the queued job(s) of the page. Returns how many times Botcake was asked. */
    private function work(CheckImageFlow $job): int
    {
        $before = $this->asked;
        $this->nextRequest();
        app()->call([$job, 'handle']);

        return $this->asked - $before;
    }

    public function test_s_333_5_1_fifty_failures_in_15_minutes_start_one_recheck_and_the_next_failure_after_that_another(): void
    {
        foreach (range(1, 50) as $i) {
            $this->failImage($i % 2 ? 'Page Uno' : ' PAGE  uno ');
            if ($i === 8) {
                // The job ran 2 minutes after the first failure: its end does not open the door again.
                $this->assertGreaterThan(0, $this->work(new CheckImageFlow('Page Uno')));
            }
            $this->travel(17)->seconds(); // 50 failures in 14 minutes and 10 seconds
        }
        Queue::assertPushed(CheckImageFlow::class, 1);

        $this->failImage('Page Dos');
        Queue::assertPushed(CheckImageFlow::class, 2);
        Queue::assertPushed(CheckImageFlow::class, fn ($j) => $j->page === 'Page Dos');

        $this->travelTo('2026-11-30 09:15:01');
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 3);
    }

    public function test_s_333_5_2_a_job_that_never_starts_blocks_for_15_minutes_at_most(): void
    {
        $this->failImage('Page Uno');
        $this->travel(899)->seconds();
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 1);

        $this->travel(2)->seconds();
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 2);
    }

    public function test_s_333_5_2_no_lock_of_a_dead_worker_is_left_on_the_job(): void
    {
        // A worker that dies keeps the lock of a ShouldBeUnique job: the dispatch after the 15 minutes could be dropped.
        $this->assertNotInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUnique::class, new CheckImageFlow('Page Uno'));
        $this->assertSame([1, 60], [(new CheckImageFlow('Page Uno'))->tries, (new CheckImageFlow('Page Uno'))->timeout]);
    }

    public function test_s_333_5_2_a_check_that_fails_or_dies_is_followed_by_another_about_15_minutes_later(): void
    {
        $this->failImage('Page Uno');
        $this->travel(120)->seconds();
        $this->http = 500;
        $this->assertGreaterThan(0, $this->work(new CheckImageFlow('Page Uno')));
        $this->assertSame('Botcake: HTTP 500', $this->stored()['error']);
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 1);

        $this->travelTo('2026-11-30 09:15:01');
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 2);
    }

    public function test_s_333_5_2_a_job_that_waited_long_is_still_15_minutes_from_the_next_check(): void
    {
        $this->failImage('Page Uno');
        $this->travel(800)->seconds(); // the queue was behind
        $this->assertGreaterThan(0, $this->work(new CheckImageFlow('Page Uno'))); // 09:13:20

        $this->travelTo('2026-11-30 09:26:19');
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 1);
        $this->travelTo('2026-11-30 09:26:21'); // its job would start at 09:28:21
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 2);
    }

    public function test_s_333_5_3_manual_and_nightly_checks_always_run_and_start_no_automatic_check_soon_after(): void
    {
        // A failure first: its job is still waiting when staff press Check again.
        $this->failImage('Page Uno');
        foreach ([1, 2, 3] as $i) {
            $before = $this->asked;
            $this->postJson('/chatblast/page-settings/image-check', ['page_name' => 'Page Uno'])->assertOk()->assertJson(['status' => 'checked']);
            $this->assertGreaterThan($before, $this->asked, 'manual check '.$i);
        }
        $before = $this->asked;
        $this->artisan('botcake:image-flow-check', ['--all' => true])->assertSuccessful();
        $this->assertGreaterThanOrEqual($before + 6, $this->asked, 'the nightly check asks for both pages');

        $this->travel(120)->seconds();
        $this->assertSame(0, $this->work(new CheckImageFlow('Page Uno')), 'the waiting job finds a newer check and skips');

        // Those checks do not open the 15 minutes of the first failure.
        $this->travelTo('2026-11-30 09:14:59');
        $this->postJson('/chatblast/page-settings/image-check', ['page_name' => 'Page Uno'])->assertOk();
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 1);
        $this->travelTo('2026-11-30 09:15:01');
        $this->failImage('Page Uno');
        Queue::assertPushed(CheckImageFlow::class, 2);
    }

    public function test_s_333_5_3_a_failure_after_a_check_again_is_new_and_starts_its_one_recheck(): void
    {
        // As spec 274 pins: the flow can break right after a good check.
        $this->flow()->run('Page Dos');
        $this->failImage('Page Dos');
        Queue::assertPushed(CheckImageFlow::class, 1);
        $this->travel(120)->seconds();
        $this->assertGreaterThan(0, $this->work(new CheckImageFlow('Page Dos')), 'the check before the failure does not skip it');

        $this->travel(60)->seconds();
        $this->flow()->run('Page Dos');
        $this->failImage('Page Dos');
        Queue::assertPushed(CheckImageFlow::class, 1);
    }

    public function test_s_333_5_2_a_job_queued_by_the_old_code_still_runs(): void
    {
        // The payload of 30efeeca: it also carries uniqueFor, and there is no marker for it.
        $old = 'O:23:"App\Jobs\CheckImageFlow":5:{s:5:"tries";i:1;s:7:"timeout";i:60;s:9:"uniqueFor";i:900;s:4:"page";s:8:"Page Uno";s:5:"delay";i:120;}';
        $job = unserialize($old);

        $this->assertSame('Page Uno', $job->page);
        $this->assertGreaterThan(0, $this->work($job));
        $this->assertTrue($this->stored()['ok']);
    }

    public function test_s_333_5_2_a_cache_that_fails_never_stops_a_check_or_a_send(): void
    {
        Exceptions::fake();
        $this->settings()->get('Page Uno', 'botcake', 'page_id');
        Cache::extend('no_marks', fn () => Cache::repository(new class extends \Illuminate\Cache\ArrayStore
        {
            public function put($key, $value, $seconds)
            {
                if (str_starts_with($key, 'image-flow:')) {
                    throw new \RuntimeException('cache down');
                }

                return parent::put($key, $value, $seconds);
            }

            public function get($key)
            {
                if (str_starts_with((string) $key, 'image-flow:')) {
                    throw new \RuntimeException('cache down');
                }

                return parent::get($key);
            }
        }));
        config(['cache.stores.no_marks' => ['driver' => 'no_marks'], 'cache.default' => 'no_marks']);

        $this->assertSame('checked', $this->flow()->run('Page Uno')['status']);
        $this->assertSame('checked', $this->flow()->run('Page Uno')['status']);
        $this->assertSame(1, $this->rows());
        $this->assertSame('2026-11-30 09:00:00', $this->badgeAt());
        $this->assertGreaterThan(0, $this->work(new CheckImageFlow('Page Uno')));
        $this->failImage('Page Uno'); // reported, the send is done
        Exceptions::assertReported(\RuntimeException::class);
    }

    // ---- S-333.6 ----

    public function test_s_333_6_1_the_prints_of_a_page_and_of_the_site_are_the_same_as_with_the_old_filter(): void
    {
        $flow = DB::table('chatbot_flows')->insertGetId(['name' => 'Main', 'graph' => '{"nodes":[]}', 'published_at' => '2026-11-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $add = fn (string $page, string $provider, string $key, string $value, bool $active = true) => DB::table('page_settings')->insert(['page_name' => $page,
            'provider' => $provider, 'key' => $key, 'value' => $value, 'active' => $active, 'replaced_at' => $active ? null : '2026-11-02 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $add(' PAGE Uno', 'chatbot', 'flow_id', (string) $flow);
        $add('Page Dos', 'chatbot', 'flow_id', '999');
        $add('page uno', 'chatbot', 'price', '100', false);
        $add('Page  Uno', 'chatbot', 'price', '100');
        $add('Page Uno', 'telesms', 'order_calls', 'on');
        $prints = fn (string $class) => app()->make(ChatbotPageCheck::class, ['settings' => new $class]);

        foreach (['Page Uno', ' page  UNO', 'Page Dos', 'Page Tres', ''] as $page) {
            $this->assertSame($prints(OldPageSettingsReads::class)->prints($page), $prints(PageSettings::class)->prints($page), $page);
        }
        $this->assertNotEmpty($prints(PageSettings::class)->prints('Page Uno')['flows']);
        $this->assertSame($prints(OldPageSettingsReads::class)->prints(), $prints(PageSettings::class)->prints());

        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            if (str_contains($q->sql, 'page_settings')) {
                $sql[] = $q->sql;
            }
        });
        $prints(PageSettings::class)->prints('Page Uno');
        $this->assertSame([
            'select "page_name" from "page_settings" group by "page_name"',
            'select page_name, MAX(id) AS max_id, MAX(replaced_at) AS max_replaced from "page_settings" where "page_name" in (?, ?, ?) and "provider" in (?, ?, ?) group by "page_name"',
            'select * from "page_settings" where "page_name" in (?, ?, ?) and "provider" = ? and "key" = ? and "active" = ? order by "id" asc',
        ], array_slice($sql, 0, 3));

        $sql = [];
        $prints(PageSettings::class)->prints();
        $this->assertSame([
            'select page_name, MAX(id) AS max_id, MAX(replaced_at) AS max_replaced from "page_settings" where "provider" in (?, ?, ?) group by "page_name"',
            'select * from "page_settings" where "provider" = ? and "key" = ? and "active" = ? order by "id" asc',
        ], array_slice($sql, 0, 2), 'the whole-site form is unchanged');
    }
}
