<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Services\OrderEncode\TelesmsOrders;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 314: ang bagong order ay ipinapadala sa TeleSMS (POST /api/v1/voice-notices/orders) sa sariling job. Fake na TeleSMS
 * (Http::fake, walang totoong tawag), tunay na FlowEngine para sa Upload to macro, at ang job ay pinapatakbo ng test.
 */
class TelesmsOrdersTest extends UploadEncodeTestCase
{
    protected const URL = 'https://telesms.example.test';
    protected const KEY = 'tsk_test_order_feed_key_0000';
    protected const POST_URL = 'https://telesms.example.test/api/v1/voice-notices/orders';

    /** @var array<int, array{0: int, 1: array}> ang mga sagot ng fake na TeleSMS, sunod-sunod; ang huli ay inuulit; 0 = timeout */
    protected array $answers = [];
    /** @var array<int, Request> */
    protected array $seen = [];
    /** @var array<int, int> */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ITEM_NAME' => 'string', 'COD' => 'string'] as $c => $type) {
            if (!Schema::hasColumn('macro_output', $c)) Schema::table('macro_output', fn (Blueprint $t) => $t->string($c)->nullable());
        }
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_28_100000_add_telesms_to_macro_output.php']]);
        Carbon::setTestNow(Carbon::parse('2026-10-23 10:20:00', 'Asia/Manila'));
        Queue::fake([\App\Jobs\EncodeOrder::class, \App\Jobs\ResumeChatbotAi::class, \App\Jobs\RunSpotAstra::class, \App\Jobs\RunEncodeAstra::class, SendOrderToTelesms::class]);
        config([
            'app.url' => 'https://likha.example.test',
            'services.telesms.url' => self::URL, 'services.telesms.order_feed_key' => self::KEY,
            'telesms.order_feed.since' => '2026-01-01T00:00:00+08:00',
        ]);
        $this->turn(self::PAGE, 'on');
        $this->fields()->set('PHONE', '0918 111 2222');
        $this->fields()->set('CXD', $this->details());
        $this->answers = [[202, ['status' => 'accepted', 'id' => 55]]];
        Cache::flush();
        Http::fake(['telesms.example.test/*' => fn (Request $r) => $this->answer($r)]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function turn(string $page, string $value): void
    {
        app(PageSettings::class)->set($page, 'telesms', 'order_calls', $value);
    }

    private function answer(Request $r)
    {
        $this->seen[] = $r;
        $a = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        if ($a[0] === 0) throw new ConnectionException('timed out');

        return Http::response($a[1], $a[0]);
    }

    /** Pinapatakbo ang mga naka-queue na job na hindi pa napapatakbo. @return array<int, SendOrderToTelesms> ang mga ibinalik (retry) */
    protected function sendJobs(): array
    {
        $released = [];
        foreach (Queue::pushed(SendOrderToTelesms::class) as $job) {
            if (in_array(spl_object_id($job), $this->ran, true)) continue;
            $this->ran[] = spl_object_id($job);
            $job->withFakeQueueInteractions()->handle(app(TelesmsOrders::class));
            if ($job->job->isReleased()) $released[] = $job;
        }

        return $released;
    }

    /** @return array<int, Request> ang mga POST sa TeleSMS */
    protected function posts(): array
    {
        return array_values(array_filter($this->seen, fn (Request $r) => $r->method() === 'POST'));
    }

    /** Isang bagong row ng order (gaya ng gawa ng isang daan), saka ang queue ng TeleSMS. */
    protected function newOrder(array $over = []): MacroOutput
    {
        $row = MacroOutput::create($over + ['TIMESTAMP' => '10:15 23-10-2026', 'ts_date' => '2026-10-23', 'PAGE' => self::PAGE, 'fb_name' => 'Ana FB',
            'FULL NAME' => 'Ana Cruz', 'PHONE NUMBER' => '9171234567', 'ITEM_NAME' => 'Slim Tea', 'COD' => '998', 'STATUS' => null]);
        app(TelesmsOrders::class)->queue($row);

        return $row;
    }

    protected function state(MacroOutput $row): ?string
    {
        return DB::table('macro_output')->where('id', $row->id)->value('telesms_state');
    }

    public function test_s_314_1_1_an_upload_insert_queues_one_job_after_commit_and_a_2xx_marks_the_row_sent_with_the_time(): void
    {
        $run = $this->go($this->uploadGraph(), 'order po, isa');

        $row = MacroOutput::sole();
        $this->assertSame('next', $this->step($run, 'n2')['port']);
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        Queue::assertPushedOn('default', SendOrderToTelesms::class);
        Queue::assertPushed(SendOrderToTelesms::class, fn (SendOrderToTelesms $j) => $j->connection === 'database' && $j->rowId === (int) $row->id);
        $this->assertSame([], $this->posts()); // ang upload ay hindi naghintay ng TeleSMS
        $this->assertSame('queued', $this->state($row));

        $this->sendJobs();

        $posts = $this->posts();
        $this->assertCount(1, $posts);
        $this->assertSame(self::POST_URL, $posts[0]->url());
        $this->assertSame(['Bearer ' . self::KEY], $posts[0]->header('Authorization'));
        $this->assertSame('application/json', $posts[0]->header('Content-Type')[0]);
        $this->assertSame('likha-mo-' . $row->id, $posts[0]->data()['external_id']);
        $this->assertSame('9181112222', $posts[0]->data()['customer_phone']);
        $fresh = DB::table('macro_output')->where('id', $row->id)->first();
        $this->assertSame('sent', $fresh->telesms_state);
        $this->assertSame('2026-10-23 10:20:00', Carbon::parse($fresh->telesms_sent_at)->format('Y-m-d H:i:s'));
    }

    public function test_s_314_1_1_the_job_is_dispatched_only_after_the_transaction_commits(): void
    {
        DB::transaction(function () {
            $this->newOrder();
            Queue::assertNotPushed(SendOrderToTelesms::class);
        });
        Queue::assertPushed(SendOrderToTelesms::class, 1);

        // Ang transaction na na-rollback: walang job.
        try {
            DB::transaction(function () {
                $this->newOrder(['FULL NAME' => 'Ben Reyes']);
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }
        Queue::assertPushed(SendOrderToTelesms::class, 1);
    }

    public function test_s_314_1_2_the_body_follows_the_contract(): void
    {
        $row = $this->newOrder(['COD' => '1,299.50', 'PHONE NUMBER' => '0917 123 4567']);
        $this->sendJobs();

        $this->assertSame([
            'external_id' => 'likha-mo-' . $row->id,
            'source' => 'likha',
            'shop_name' => 'Page Uno',
            'customer_name' => 'Ana Cruz',
            'customer_phone' => '9171234567',
            'item' => 'Slim Tea',
            'cod_amount' => 1299.5,
            'ordered_at' => '2026-10-23T10:15:00+08:00',
        ], $this->posts()[0]->data());
    }

    public function test_s_314_1_2_fb_name_when_full_name_is_empty_a_non_numeric_cod_and_empty_item_are_left_out_and_long_text_is_cut(): void
    {
        $page = str_repeat('P', 130);
        $this->turn($page, 'on');
        $row = $this->newOrder(['PAGE' => $page, 'FULL NAME' => '', 'fb_name' => str_repeat('Ñ', 125), 'COD' => 'free', 'ITEM_NAME' => null]);
        $this->sendJobs();

        $body = $this->posts()[0]->data();
        $this->assertSame(str_repeat('P', 120), $body['shop_name']);
        $this->assertSame(str_repeat('Ñ', 120), $body['customer_name']);
        $this->assertArrayNotHasKey('cod_amount', $body);
        $this->assertArrayNotHasKey('item', $body);
        $this->assertSame('likha-mo-' . $row->id, $body['external_id']);

        $long = $this->newOrder(['ITEM_NAME' => str_repeat('i', 300), 'COD' => '998']);
        $this->sendJobs();
        $body = $this->posts()[1]->data();
        $this->assertSame(str_repeat('i', 255), $body['item']);
        $this->assertSame(998, $body['cod_amount']);
        $this->assertSame('likha-mo-' . $long->id, $body['external_id']);
    }

    public function test_s_314_1_2_the_incepxion_site_sends_its_own_source_and_ref(): void
    {
        config(['app.url' => 'https://incepxion.example.test']);
        $row = $this->newOrder();
        $this->sendJobs();

        $body = $this->posts()[0]->data();
        $this->assertSame('incepxion', $body['source']);
        $this->assertSame('incepxion-mo-' . $row->id, $body['external_id']);
    }

    public function test_s_314_1_5_the_same_row_queued_twice_gives_one_job_and_a_duplicate_answer_counts_as_sent(): void
    {
        $row = $this->newOrder();
        app(TelesmsOrders::class)->queue($row->fresh()); // ang ikalawang queue (hal. double tap): walang ikalawang job
        Queue::assertPushed(SendOrderToTelesms::class, 1);

        // Ang ikalawang dispatch ng parehong row (hal. retry na naulit): ang una ay "duplicate" sa TeleSMS, ang ikalawa ay walang tawag.
        SendOrderToTelesms::dispatch((int) $row->id, now()->addHours(6)->getTimestamp());
        $this->answers = [[200, ['status' => 'duplicate', 'id' => 55]]];
        $this->sendJobs();

        $this->assertCount(1, $this->posts());
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_314_2_1_a_page_without_the_setting_or_switched_off_sends_nothing_and_writes_no_state(): void
    {
        $none = $this->newOrder(['PAGE' => 'Page Dos']);
        $this->turn(self::PAGE, 'off');
        $off = $this->newOrder();

        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertNull($this->state($none));
        $this->assertNull($this->state($off));
        $this->assertSame([], $this->posts());
    }

    public function test_s_314_2_2_an_empty_url_or_key_sends_nothing_and_nothing_errors(): void
    {
        config(['services.telesms.url' => '']);
        $a = $this->newOrder();
        config(['services.telesms.url' => self::URL, 'services.telesms.order_feed_key' => '']);
        $b = $this->newOrder();

        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertNull($this->state($a));
        $this->assertNull($this->state($b));

        // Ang key na nawala habang naka-queue na: walang tawag, naiiwang queued (makikita bilang stuck).
        config(['services.telesms.order_feed_key' => self::KEY]);
        $c = $this->newOrder();
        config(['services.telesms.order_feed_key' => '']);
        $this->sendJobs();
        $this->assertSame([], $this->posts());
        $this->assertSame('queued', $this->state($c));
    }

    public function test_s_314_2_3_no_go_live_a_row_from_before_the_go_live_or_an_order_older_than_24_hours_is_not_sent(): void
    {
        config(['telesms.order_feed.since' => '']);
        $noGoLive = $this->newOrder();
        config(['telesms.order_feed.since' => '2026-10-23T10:20:01+08:00']); // ang row ay nagawa 10:20:00
        $beforeGoLive = $this->newOrder();
        config(['telesms.order_feed.since' => '2026-01-01T00:00:00+08:00']);
        $old = $this->newOrder(['TIMESTAMP' => '10:19 22-10-2026']); // 24 oras at 1 minuto
        $unreadable = $this->newOrder(['TIMESTAMP' => '2026-10-23 10:15']);
        $edge = $this->newOrder(['TIMESTAMP' => '10:20 22-10-2026']); // eksaktong 24 oras: ipinapadala pa

        foreach ([$noGoLive, $beforeGoLive, $old, $unreadable] as $row) $this->assertNull($this->state($row));
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        Queue::assertPushed(SendOrderToTelesms::class, fn (SendOrderToTelesms $j) => $j->rowId === (int) $edge->id);
    }

    public function test_s_314_2_4_a_phone_that_is_not_ten_digits_after_normalising_is_not_sent_and_is_marked(): void
    {
        $bad = $this->newOrder(['PHONE NUMBER' => '0917 123 456']);
        $none = $this->newOrder(['PHONE NUMBER' => null]);
        $plus = $this->newOrder(['PHONE NUMBER' => '+63 917 123 4567']);

        $this->assertSame('skipped:invalid_phone', $this->state($bad));
        $this->assertSame('skipped:invalid_phone', $this->state($none));
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        $this->sendJobs();
        $this->assertSame('9171234567', $this->posts()[0]->data()['customer_phone']);
        $this->assertSame('sent', $this->state($plus));
    }

    public function test_s_314_2_5_cannot_proceed_when_the_job_runs_is_not_sent(): void
    {
        $row = $this->newOrder();
        MacroOutput::query()->whereKey($row->id)->update(['STATUS' => 'CANNOT PROCEED']);
        $this->sendJobs();

        $this->assertSame([], $this->posts());
        $this->assertSame('skipped:cannot_proceed', $this->state($row));
    }

    public function test_s_314_3_5_writing_the_state_never_changes_updated_at(): void
    {
        $row = $this->newOrder();
        $before = DB::table('macro_output')->where('id', $row->id)->value('updated_at');
        Carbon::setTestNow(Carbon::parse('2026-10-23 11:20:00', 'Asia/Manila'));

        $this->sendJobs();

        $after = DB::table('macro_output')->where('id', $row->id)->first();
        $this->assertSame('sent', $after->telesms_state);
        $this->assertSame($before, $after->updated_at);
        $this->assertSame('2026-10-23 11:20:00', Carbon::parse($after->telesms_sent_at)->format('Y-m-d H:i:s'));
    }
}
