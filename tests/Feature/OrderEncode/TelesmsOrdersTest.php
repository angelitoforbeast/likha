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

/** Spec 314: ang padala sa TeleSMS mula sa Upload to macro at Encode order, ang body, ang mga bantay at ang mga pagpalya. */
class TelesmsOrdersTest extends TelesmsTestCase
{

    public function test_s_314_1_1_an_upload_insert_queues_one_job_after_commit_and_a_2xx_marks_the_row_sent_with_the_time(): void
    {
        $run = $this->go($this->uploadGraph(), 'order po, isa');

        $row = MacroOutput::sole();
        $this->assertSame('next', $this->step($run, 'n2')['port']);
        Queue::assertPushed(SendOrderToTelesms::class, 1);
        Queue::assertPushedOn('default', SendOrderToTelesms::class);
        Queue::assertPushed(SendOrderToTelesms::class, fn (SendOrderToTelesms $j) => $j->connection === 'database' && $j->rowId === (int) $row->id);
        $this->assertSame([], $this->posts()); // ang upload ay hindi naghintay ng TeleSMS
        $this->assertSame('waiting', $this->state($row)); // spec 319: waits for the encode result; the one job is the backstop
        Queue::assertPushed(SendOrderToTelesms::class, fn (SendOrderToTelesms $j) => $j->backstop && $j->delay !== null);

        $this->sendJobs();

        $posts = $this->posts();
        $this->assertCount(1, $posts);
        $this->assertSame(self::POST_URL, $posts[0]->url());
        $this->assertSame(['Bearer ' . self::KEY], $posts[0]->header('Authorization'));
        $this->assertSame('application/json', $posts[0]->header('Content-Type')[0]);
        $this->assertSame('likha-mo-' . $row->id, $posts[0]->data()['external_id']);
        $this->assertSame('9181112222', $posts[0]->data()['customer_phone']);
        $fresh = DB::table('macro_output_telesms')->where('macro_output_id', $row->id)->first();
        $this->assertSame('sent', $fresh->state);
        $this->assertSame('2026-10-23 10:20:00', Carbon::parse($fresh->sent_at)->format('Y-m-d H:i:s'));
    }

    public function test_s_314_1_1_the_job_is_dispatched_only_after_the_transaction_commits(): void
    {
        DB::transaction(function () {
            $this->newOrder();
            Queue::assertNotPushed(SendOrderToTelesms::class);
            $this->assertSame(0, DB::table('macro_output_telesms')->count()); // walang sulat sa loob ng transaction ng order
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
        config(['app.url' => 'https://incepxion.example.test', 'company.default' => 'incepxion']); // spec 368-1: the server's company is APP_COMPANY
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
        $future = $this->newOrder(['TIMESTAMP' => '11:21 23-10-2026']); // lampas isang oras sa hinaharap (hal. maling taon o oras sa sheet)

        foreach ([$noGoLive, $beforeGoLive, $old, $unreadable, $future] as $row) $this->assertNull($this->state($row));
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

        $this->assertSame('sent', $this->state($row));
        $this->assertSame($before, DB::table('macro_output')->where('id', $row->id)->value('updated_at')); // walang sulat sa macro_output
        $this->assertSame('2026-10-23 11:20:00', Carbon::parse(DB::table('macro_output_telesms')->where('macro_output_id', $row->id)->value('sent_at'))->format('Y-m-d H:i:s'));
    }

    public function test_s_314_1_1_an_encode_order_run_sends_the_new_row(): void
    {
        $o = $this->liveOrder($this->details());
        $row = MacroOutput::findOrFail($o->macro_output_id);
        // Spec 319: the backstop, and the send that the encode result released (the run proceeds, so at once).
        Queue::assertPushed(SendOrderToTelesms::class, 2);
        Queue::assertPushed(SendOrderToTelesms::class, fn (SendOrderToTelesms $j) => !$j->backstop && $j->delay === null);
        $this->sendJobs();
        $this->assertSame('likha-mo-' . $row->id, $this->posts()[0]->data()['external_id']);
        $this->assertSame('9171234567', $this->posts()[0]->data()['customer_phone']);
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_314_1_4_an_upload_update_or_the_encode_of_an_uploaded_row_is_not_a_new_order_and_sends_nothing_more(): void
    {
        $this->go($this->uploadGraph(), "hello\nBlk 5 Bungad QC", '2026-10-23 10:15');
        $this->sendJobs();
        $this->travel(2)->seconds();
        $this->go($this->uploadGraph(['mode' => 'update']), "hello\nBlk 5 Bungad QC\nsa may simbahan po", '2026-10-23 10:16');

        // Ang encode ng row na isinulat ng upload: isinusulat sa parehong row (LiveOrder::encodeRow), hindi bagong row.
        $o = \App\Models\OrderEncode::orderBy('id')->first();
        $o->update(['status' => 'queued', 'input' => array_merge((array) $o->input, ['encode' => ['node' => 'n5', 'astra' => false]])]);
        app(\App\Services\OrderEncode\Runner::class)->run($o->fresh());

        $this->assertSame(1, MacroOutput::count());
        Queue::assertPushed(SendOrderToTelesms::class, 2); // spec 319: the backstop and the one send it released; the encode adds none
        $this->sendJobs();
        $this->assertCount(1, $this->posts());
        $this->assertSame('sent', $this->state(MacroOutput::sole()));
    }

    public function test_s_314_2_3_an_old_order_is_not_sent_from_the_upload_or_the_encode_path(): void
    {
        $this->go($this->uploadGraph(), 'order po', '2026-10-22 10:19');
        $old = $this->liveOrder($this->details(), [0 => '10:19 22-10-2026'], self::PSID + 5);
        config(['telesms.order_feed.since' => '2026-10-23T10:20:01+08:00']);
        $this->go($this->uploadGraph(), 'order po', '2026-10-23 10:15', null, false, self::PSID + 6);

        $this->assertSame(3, MacroOutput::count());
        $this->assertNotNull($old->macro_output_id);
        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertSame(0, DB::table('macro_output_telesms')->count());
    }

    public function test_s_314_2_6_a_flow_test_run_creates_no_order_and_sends_nothing(): void
    {
        $run = $this->go($this->uploadGraph(), 'order po', '2026-10-23 10:15', null, true);

        $this->assertSame('next', $this->step($run, 'n2')['port']);
        $this->assertSame(0, MacroOutput::count());
        Queue::assertNotPushed(SendOrderToTelesms::class);
        $this->assertSame([], $this->posts());
    }

    public function test_s_314_3_4_telesms_down_or_a_broken_queue_never_slows_or_fails_the_order(): void
    {
        // TeleSMS down: ang order ay nagawa nang walang tawag; ang job ang naghihintay at umuulit.
        $this->answers = [[0, []]];
        $run = $this->go($this->uploadGraph(), 'order po');
        $this->assertSame('next', $this->step($run, 'n2')['port']);
        $this->assertSame([], $this->posts());
        $this->assertCount(1, $this->sendJobs()); // released (retry), hindi error
        $this->assertSame('queued', $this->state(MacroOutput::sole()));

        // Ang push ng job na pumapalya (hal. walang jobs table): ang order ay nagawa pa rin, naiwang queued (makikita bilang stuck).
        $dispatcher = \Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->andReturnUsing(function ($job) {
            if ($job instanceof SendOrderToTelesms) throw new \RuntimeException('queue down');

            return null;
        });
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);
        $run = $this->go($this->uploadGraph(), 'order po', '2026-10-23 10:16', null, false, self::PSID + 1);
        $this->assertSame('next', $this->step($run, 'n2')['port']);
        $this->assertSame(2, MacroOutput::count());
        $this->app->forgetInstance(\Illuminate\Contracts\Bus\Dispatcher::class);

        // Ang setting na hindi mabasa (hal. database error sa page_settings): walang padala, ang order ay nagawa pa rin.
        $this->app->instance(\App\Services\PageSettings::class, new class extends \App\Services\PageSettings {
            public function get(string $page, string $provider, string $key): ?string
            {
                throw new \RuntimeException('page_settings down');
            }
        });
        $row = MacroOutput::create(['TIMESTAMP' => '10:15 23-10-2026', 'PAGE' => self::PAGE, 'FULL NAME' => 'Cara Lim', 'PHONE NUMBER' => '9171234567']);
        app(TelesmsOrders::class)->queue($row);
        Queue::assertNotPushed(SendOrderToTelesms::class, fn (SendOrderToTelesms $j) => $j->rowId === (int) $row->id);
        $this->assertNull($this->state($row));
    }

    public function test_s_316_3_3_an_upload_to_macro_row_has_no_place_fields_yet_and_sends_the_shop_details_lines(): void
    {
        $this->go($this->uploadGraph(), 'order po, isa');
        $row = MacroOutput::sole();
        $this->sendJobs();

        // Ang SHOP DETAILS ng page na ito ay "PAGE: Page Uno\nPRICE: ₱998"; ang address ay sa Encode order pa.
        $this->assertSame([
            'external_id' => 'likha-mo-' . $row->id,
            'source' => 'likha',
            'shop_name' => 'Page Uno',
            'customer_name' => 'Ana Cruz',
            'customer_phone' => '9181112222',
            'cod_amount' => 998,
            'details' => ['PRICE' => '₱998'],
            'ordered_at' => '2026-10-23T10:15:00+08:00',
        ], $this->posts()[0]->data());
    }

    public function test_s_316_3_3_an_encode_order_row_sends_all_four_place_fields_and_the_shop_details_lines(): void
    {
        $o = $this->liveOrder($this->details());
        $row = MacroOutput::findOrFail($o->macro_output_id);
        $this->sendJobs();

        // Ang lugar ay ang isinulat ng encode (Metro Manila / Quezon City / Bungad, Blk 5 Lot 3 sa CXD).
        $this->assertSame([
            'external_id' => 'likha-mo-' . $row->id,
            'source' => 'likha',
            'shop_name' => 'Page Uno',
            'customer_name' => 'Ana Cruz',
            'customer_phone' => '9171234567',
            'item' => '2 x GLOW SERUM',
            'cod_amount' => 998,
            'province' => 'METRO-MANILA',
            'city' => 'QUEZON-CITY',
            'barangay' => 'BUNGAD',
            'address' => 'Blk 5 Lot 3',
            'details' => ['ITEM' => 'GLOW SERUM', 'PRICE' => '₱998', 'QUANTITY' => '2'],
            'ordered_at' => '2026-10-23T10:15:00+08:00',
        ], $this->posts()[0]->data());
        $this->assertSame(['METRO-MANILA', 'QUEZON-CITY', 'BUNGAD'], [$row->PROVINCE, $row->CITY, $row->BARANGAY]);
    }
}
