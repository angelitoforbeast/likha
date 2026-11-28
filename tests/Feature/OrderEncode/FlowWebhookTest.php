<?php

namespace Tests\Feature\OrderEncode;

use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Services\Chatbot\FlowRun;
use App\Services\Chatbot\WebhookDestinations;
use App\Services\Chatbot\WebhookHosts;
use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 321: the Webhook step of the flow. It posts the run's order row to a destination: the built-in TeleSMS (the existing
 * send path and its once-only guard) or a saved destination (Order JSON, one try, a record per order and destination).
 * The real FlowEngine runs the flow; TeleSMS and the other receiver are HTTP fakes; DNS is a fake resolver.
 */
class FlowWebhookTest extends TelesmsTestCase
{
    private const HOOK_URL = 'https://hooks.example.com/orders';
    private const HOOK_KEY = 'whk_live_secret_0001';
    private const ORDER_JSON_FIELDS = ['external_id', 'source', 'shop_name', 'customer_name', 'customer_phone', 'item', 'cod_amount', 'province', 'city', 'barangay', 'address', 'details', 'ordered_at'];

    /** @var array<int, array{0: int, 1: mixed}> the receiver's answers in turn; the last repeats; 0 = no answer */
    private array $hookAnswers = [];
    /** @var array<int, array{0: Request, 1: array}> the requests to the receiver and their transfer options */
    private array $hookSeen = [];
    /** @var array<string, array<int, string>> host => the addresses the fake DNS gives */
    private array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_11_29_100000_create_flow_webhook_sends_table.php']]);
        $this->hookAnswers = [[200, ['ok' => true]]];
        $this->dns = ['hooks.example.com' => ['93.184.216.34']];
        $test = $this;
        $this->app->instance(WebhookHosts::class, new class($test) extends WebhookHosts {
            public function __construct(private object $test)
            {
            }

            public function resolve(string $host): array
            {
                return $this->test->addresses($host);
            }
        });
        $this->fakeHooks();
    }

    public function addresses(string $host): array
    {
        return $this->dns[strtolower($host)] ?? [];
    }

    private function fakeHooks(): void
    {
        Http::fake(['hooks.example.com/*' => function (Request $r, array $options) {
            $this->hookSeen[] = [$r, $options];
            $a = count($this->hookAnswers) > 1 ? array_shift($this->hookAnswers) : $this->hookAnswers[0];
            if ($a[0] === 0) throw new ConnectionException('timed out');

            return Http::response($a[1], $a[0]);
        }]);
    }

    protected function gpt(array $answers = []): void
    {
        parent::gpt($answers);
        $this->fakeHooks();
    }

    /** A saved destination (Order JSON unless said). */
    private function hooks(string $format = 'order_json', string $url = self::HOOK_URL, string $name = 'Hooks'): string
    {
        $r = app(WebhookDestinations::class)->add($name, $url, $format, self::HOOK_KEY, null);
        $this->assertNull($r['error']);

        return $r['id'];
    }

    /** Start → [n2 Upload to macro →] [n5 Encode order (waits) →] n6 Webhook → next n3 End, failed n4 End. */
    private function webhookGraph(string $destination, bool $upload = true, bool $encode = false): array
    {
        $nodes = ['n6' => ['webhook', ['destination' => $destination]], 'n3' => ['end'], 'n4' => ['end']];
        $edges = [['n6', 'next', 'n3'], ['n6', 'failed', 'n4']];
        $first = 'n6';
        if ($encode) {
            $nodes = ['n5' => ['encode_macro', ['astra' => false, 'wait_result' => true, 'max_wait' => 180]]] + $nodes;
            $edges = array_merge([['n5', 'next', 'n6'], ['n5', 'timeout', 'n6'], ['n5', 'failed', 'n4']], $edges);
            $first = 'n5';
        }
        if ($upload) {
            $nodes = ['n2' => ['upload_macro', $this->uploadConfig()]] + $nodes;
            $edges = array_merge([['n2', 'next', $first], ['n2', 'failed', 'n4']], $edges);
            $first = 'n2';
        }

        return $this->graph($nodes, array_merge([['n1', 'next', $first]], $edges));
    }

    /** @return array<int, Request> the POSTs to the receiver */
    private function hookPosts(): array
    {
        return array_values(array_map(fn ($s) => $s[0], array_filter($this->hookSeen, fn ($s) => $s[0]->method() === 'POST')));
    }

    private function record(int $rowId, string $destination): ?object
    {
        return DB::table('flow_webhook_sends')->where('macro_output_id', $rowId)->where('destination', $destination)->first();
    }

    private function webhookStep(FlowRun $run): array
    {
        return $this->step($run, 'n6');
    }

    // ---- S-321.2 The step ----

    public function test_s_321_2_1_the_step_posts_the_order_row_upload_to_macro_saved_in_the_same_run(): void
    {
        $id = $this->hooks();
        $run = $this->go($this->webhookGraph($id));
        $row = MacroOutput::sole();

        $this->assertCount(1, $this->hookPosts());
        $this->assertSame('likha-mo-' . $row->id, $this->hookPosts()[0]->data()['external_id']);
        $this->assertSame(['next', 'Posted order likha-mo-' . $row->id . ' to Hooks (HTTP 200)'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
        $this->assertSame('sent', $this->record((int) $row->id, $id)->state);
    }

    public function test_s_321_2_1_without_upload_in_the_run_it_posts_the_customers_open_row_as_encode_order_does(): void
    {
        $id = $this->hooks();
        $open = $this->existing(['TIMESTAMP' => '10:10 23-10-2026']);

        $run = $this->go($this->webhookGraph($id, upload: false));

        $this->assertCount(1, $this->hookPosts());
        $this->assertSame('likha-mo-' . $open->id, $this->hookPosts()[0]->data()['external_id']);
        $this->assertSame('next', $this->webhookStep($run)['port']);
    }

    public function test_s_321_2_2_with_no_order_row_in_the_run_it_goes_next_with_no_order_row_and_posts_nothing(): void
    {
        foreach ([$this->hooks(), 'telesms'] as $dest) {
            $run = $this->go($this->webhookGraph($dest, upload: false));

            $this->assertSame(['next', 'No order row'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
            $this->assertSame('end', $run->path[count($run->path) - 1]['type']);
        }
        $this->assertSame([], $this->hookPosts());
        $this->assertSame([], $this->posts());
        $this->assertSame(0, DB::table('flow_webhook_sends')->count());
        $this->assertSame(0, DB::table(TelesmsOrders::TABLE)->count());
    }

    public function test_s_321_2_3_in_the_test_tab_it_never_posts_and_says_what_it_would_post_and_which_fields(): void
    {
        $id = $this->hooks();
        $open = $this->existing(['TIMESTAMP' => '10:10 23-10-2026']);

        $run = $this->go($this->webhookGraph($id, upload: false), test: true);
        $this->assertSame('next', $this->webhookStep($run)['port']);
        $this->assertSame('Test: would post order likha-mo-' . $open->id . ' to Hooks: fields ' . implode(', ', self::ORDER_JSON_FIELDS), $this->webhookStep($run)['note']);

        $tele = $this->go($this->webhookGraph('telesms', upload: false), test: true);
        $fields = array_keys(app(TelesmsOrders::class)->payload($open->fresh()));
        $this->assertSame('Test: would post order likha-mo-' . $open->id . ' to TeleSMS: fields ' . implode(', ', $fields), $this->webhookStep($tele)['note']);

        // Upload to macro saves nothing in Test: there is no row of this run.
        MacroOutput::query()->delete();
        $none = $this->go($this->webhookGraph($id), test: true);
        $this->assertSame('Test: would post order (no order row in this test) to Hooks: fields ' . implode(', ', self::ORDER_JSON_FIELDS), $this->webhookStep($none)['note']);

        $this->assertSame([], $this->hookPosts());
        $this->assertSame([], $this->posts());
        $this->assertSame(0, DB::table('flow_webhook_sends')->count());
        $this->assertSame(0, DB::table(TelesmsOrders::TABLE)->count());
    }

    // ---- S-321.3 TeleSMS format (the built-in destination) ----

    public function test_s_321_3_1_the_body_is_exactly_the_telesms_payload_posted_through_the_existing_send_path(): void
    {
        $run = $this->go($this->webhookGraph('telesms'));
        $row = MacroOutput::sole();

        $this->assertCount(1, $this->posts());
        $post = $this->posts()[0];
        $this->assertSame(self::POST_URL, $post->url());
        $this->assertSame('Bearer ' . self::KEY, $post->header('Authorization')[0]);
        $this->assertSame(app(TelesmsOrders::class)->payload($row->fresh()), $post->data());
        $this->assertSame('sent', $this->state($row));
        $this->assertSame(['next', 'Posted order likha-mo-' . $row->id . ' to TeleSMS'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
    }

    public function test_s_321_3_2_the_step_first_then_the_encode_release_the_backstop_and_the_sweep_give_exactly_one_post(): void
    {
        // Page on: Upload to macro makes the order waiting (spec 319) and the step posts it in the same run.
        $this->go($this->webhookGraph('telesms'));
        $row = MacroOutput::sole();
        $this->assertCount(1, $this->posts());

        app(TelesmsOrders::class)->release((int) $row->id); // the encode result's release
        $this->travel(TelesmsOrders::backstopSeconds() + 1)->seconds();
        $this->sendJobs(); // the backstop job
        $this->travel(10)->minutes();
        Artisan::call('telesms:orders-resume'); // the sweep
        $this->sendJobs();
        $this->go($this->webhookGraph('telesms', upload: false), runId: 'again'); // the step once more, on the open row

        $this->assertCount(1, $this->posts());
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_321_3_2_the_step_after_encode_order_waits_for_its_result_posts_once_with_the_encoded_place(): void
    {
        // The owner's placement: Upload to macro → Encode order (wait for the result) → Webhook TeleSMS, on the real runner.
        $flow = \App\Models\ChatbotFlow::create(['name' => 'Orders', 'graph' => $this->webhookGraph('telesms', encode: true)]);
        DB::table('chatbot_flows')->where('id', $flow->id)->update(['published_at' => now()]);
        app(\App\Services\Chatbot\ChatbotPage::class)->link(self::PAGE, $flow->fresh());
        Cache::put(\App\Services\Chatbot\ChatbotAiPool::BEAT, ['at' => now()->getTimestamp(), 'owner' => 'test-pool'], 3600);
        $chat = \App\Models\BotcakeChat::create(['page_id' => self::PAGE_ID, 'page_name' => self::PAGE, 'psid' => (string) self::PSID, 'name' => 'Ana Cruz',
            'message' => 'order po', 'payload' => [], 'received_at' => now()]);

        app(\App\Services\Chatbot\ChatbotRunner::class)->handle($chat->id);
        $row = MacroOutput::sole();
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row));
        $this->assertSame([], $this->posts());

        // The encode result: encoded() releases the order to a send job; the resumed run reaches the step.
        foreach (Queue::pushed(\App\Jobs\EncodeOrder::class) as $job) $job->handle(app(\App\Services\OrderEncode\Runner::class));
        foreach (Queue::pushed(\App\Jobs\ResumeChatbotAi::class) as $job) $job->handle(app(\App\Services\Chatbot\ChatbotRunner::class));
        $this->travel(TelesmsOrders::backstopSeconds() + 1)->seconds();
        $this->sendJobs();

        $this->assertCount(1, $this->posts());
        $this->assertSame('METRO-MANILA', $this->posts()[0]->data()['province']);
        $this->assertSame('sent', $this->state($row));
    }

    public function test_s_321_3_2_the_automatic_send_first_then_the_step_posts_nothing_and_goes_next(): void
    {
        $row = $this->newOrder(['botcake_psid' => (string) self::PSID]);
        $this->sendJobs();
        $this->assertCount(1, $this->posts());

        $run = $this->go($this->webhookGraph('telesms', upload: false));

        $this->assertCount(1, $this->posts());
        $this->assertSame(['next', 'Already posted order likha-mo-' . $row->id . ' to TeleSMS'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
    }

    public function test_s_321_3_3_a_waiting_row_is_released_by_the_step_at_once_not_by_the_backstop(): void
    {
        $this->go($this->webhookGraph('telesms'));
        $row = MacroOutput::sole();

        // The row was waiting (its backstop job was pushed) and no send job ran: the step itself posted it.
        Queue::assertPushed(SendOrderToTelesms::class, fn ($j) => $j->backstop && $j->rowId === (int) $row->id);
        Queue::assertNotPushed(SendOrderToTelesms::class, fn ($j) => !$j->backstop);
        $this->assertSame('sent', $this->state($row));
        $this->assertCount(1, $this->posts());
        $this->travel(TelesmsOrders::backstopSeconds() + 1)->seconds();
        $this->sendJobs();
        $this->assertCount(1, $this->posts());
    }

    public function test_s_321_3_4_with_the_page_switch_off_the_step_still_posts_and_its_retry_is_not_page_off(): void
    {
        $this->turn(self::PAGE, 'off');
        $run = $this->go($this->webhookGraph('telesms'));
        $row = MacroOutput::sole();
        $this->assertSame('sent', $this->state($row));
        $this->assertCount(1, $this->posts());
        $this->assertSame('next', $this->webhookStep($run)['port']);

        // TeleSMS does not answer: the step goes failed, the normal job retries the order, still on the off page.
        $this->fields(self::PSID + 1)->set('PHONE', '0918 333 4444');
        $this->fields(self::PSID + 1)->set('CXD', $this->details());
        $this->answers = [[503, ['message' => 'down']], [202, ['status' => 'accepted']]];
        $run2 = $this->go($this->webhookGraph('telesms'), runId: 'other', psid: self::PSID + 1);
        $second = MacroOutput::query()->orderByDesc('id')->first();
        $this->assertSame(['failed', 'TeleSMS did not answer: retrying in the background'], [$this->step($run2, 'n6')['port'], $this->step($run2, 'n6')['note']]);
        $this->assertSame(TelesmsOrders::QUEUED, $this->state($second));
        $this->sendJobs();
        $this->assertSame('sent', $this->state($second));
        $this->assertCount(3, $this->posts());
    }

    public function test_s_321_3_4_with_the_page_switch_off_and_no_step_nothing_is_posted_as_before(): void
    {
        $this->turn(self::PAGE, 'off');
        $this->go($this->uploadGraph());
        $this->sendJobs();

        $this->assertSame([], $this->posts());
        $this->assertNull($this->state(MacroOutput::sole()));
    }

    public function test_s_321_3_5_telesms_answering_duplicate_counts_as_success(): void
    {
        $this->answers = [[200, ['status' => 'duplicate', 'id' => 55]]];
        $run = $this->go($this->webhookGraph('telesms'));

        $this->assertSame('sent', $this->state(MacroOutput::sole()));
        $this->assertSame('next', $this->webhookStep($run)['port']);
    }

    public function test_s_321_3_6_a_refusal_goes_out_failed_and_an_order_that_failed_before_is_not_posted_again(): void
    {
        $this->answers = [[422, ['errors' => ['customer_phone' => ['bad']]]]];
        $run = $this->go($this->webhookGraph('telesms'));
        $row = MacroOutput::sole();
        $this->assertSame('failed:422:customer_phone', $this->state($row));
        $this->assertSame(['failed', 'TeleSMS refused order likha-mo-' . $row->id . ': failed:422:customer_phone'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
        $this->assertSame('n4', $run->path[count($run->path) - 1]['node']);

        $again = $this->go($this->webhookGraph('telesms', upload: false), runId: 'later');
        $this->assertCount(1, $this->posts());
        $this->assertSame('failed', $this->step($again, 'n6')['port']);
    }

    public function test_s_321_3_7_the_go_live_and_the_24_hour_age_still_guard_the_step(): void
    {
        config(['telesms.order_feed.since' => null]);
        $run = $this->go($this->webhookGraph('telesms'));

        $this->assertSame([], $this->posts());
        $this->assertSame(['next', 'Not posted to TeleSMS: the order is not new (go-live or 24 h age)'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
    }

    // ---- S-321.4 Order JSON format ----

    public function test_s_321_4_1_order_json_posts_the_order_fields_with_bearer_key_json_and_a_ten_second_timeout(): void
    {
        $id = $this->hooks();
        $this->go($this->webhookGraph($id));
        $row = MacroOutput::sole()->fresh();

        [$req, $options] = $this->hookSeen[0];
        $this->assertSame(self::HOOK_URL, $req->url());
        $this->assertSame('Bearer ' . self::HOOK_KEY, $req->header('Authorization')[0]);
        $this->assertSame('application/json', $req->header('Content-Type')[0]);
        $this->assertSame(10, (int) $options['timeout']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['hooks.example.com:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);

        $tele = app(TelesmsOrders::class)->payload($row);
        $want = [];
        foreach (self::ORDER_JSON_FIELDS as $f) $want[$f] = $tele[$f] ?? null;
        if ($want['details'] === null) $want['details'] = [];
        $this->assertSame(self::ORDER_JSON_FIELDS, array_keys($req->data()));
        $this->assertSame($want, $req->data());
        $this->assertSame(['likha-mo-' . $row->id, 'likha', 'Page Uno', '2026-10-23T10:15:00+08:00'], [$req['external_id'], $req['source'], $req['shop_name'], $req['ordered_at']]);
        $this->assertSame(['PRICE' => '₱998'], $req['details']);
    }

    public function test_s_321_4_2_one_try_a_failure_goes_out_failed_and_is_recorded(): void
    {
        $id = $this->hooks();
        $this->hookAnswers = [[0, null]];
        $run = $this->go($this->webhookGraph($id));
        $row = MacroOutput::sole();

        $this->assertCount(1, $this->hookPosts());
        $this->assertSame(['failed', 'Post to Hooks failed: no answer'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
        $rec = $this->record((int) $row->id, $id);
        $this->assertSame(['failed', null], [$rec->state, $rec->http_code]);
        Queue::assertNotPushed(SendOrderToTelesms::class, fn ($j) => !$j->backstop);
    }

    public function test_s_321_4_3_each_order_and_destination_is_posted_at_most_once_on_success(): void
    {
        $id = $this->hooks();
        $this->hookAnswers = [[500, 'oops'], [200, ['ok' => true]]];
        $this->go($this->webhookGraph($id));
        $row = MacroOutput::sole();
        $this->assertSame('failed', $this->record((int) $row->id, $id)->state);

        $second = $this->go($this->webhookGraph($id, upload: false), runId: 'b'); // a failure may be posted again
        $this->assertSame('sent', $this->record((int) $row->id, $id)->state);
        $this->assertSame('next', $this->step($second, 'n6')['port']);

        $third = $this->go($this->webhookGraph($id, upload: false), runId: 'c');
        $this->assertCount(2, $this->hookPosts());
        $this->assertSame(['next', 'Already posted order likha-mo-' . $row->id . ' to Hooks'], [$this->step($third, 'n6')['port'], $this->step($third, 'n6')['note']]);

        // Another destination is its own pair.
        $other = $this->hooks(name: 'Hooks 2');
        $this->go($this->webhookGraph($other, upload: false), runId: 'd');
        $this->assertCount(3, $this->hookPosts());
    }

    public function test_s_321_4_4_the_record_keeps_state_http_code_and_time_never_the_body(): void
    {
        $id = $this->hooks();
        $this->go($this->webhookGraph($id));
        $row = MacroOutput::sole();

        $this->assertSame(['id', 'macro_output_id', 'destination', 'state', 'http_code', 'reason', 'flow_id', 'node_id', 'sent_at', 'created_at', 'updated_at'], Schema::getColumnListing('flow_webhook_sends'));
        $rec = (array) $this->record((int) $row->id, $id);
        $this->assertSame(['sent', 200, 5, 'n6'], [$rec['state'], (int) $rec['http_code'], (int) $rec['flow_id'], $rec['node_id']]);
        $this->assertNotNull($rec['sent_at']);
        $all = json_encode(DB::table('flow_webhook_sends')->get());
        foreach (['Ana Cruz', '9181112222', self::HOOK_KEY, 'Page Uno'] as $secret) $this->assertStringNotContainsString($secret, $all);
    }

    public function test_s_321_4_5_the_answer_body_is_untrusted_only_the_code_and_a_short_clean_reason_are_kept(): void
    {
        $id = $this->hooks();
        $this->hookAnswers = [[422, ['message' => "<script>alert('x')</script> Bad phone\n" . str_repeat('z', 300), 'token' => 'leak-me']]];
        $run = $this->go($this->webhookGraph($id));
        $rec = $this->record((int) MacroOutput::sole()->id, $id);

        $this->assertSame([422, 'failed'], [(int) $rec->http_code, $rec->state]);
        $this->assertLessThanOrEqual(80, mb_strlen((string) $rec->reason));
        $this->assertDoesNotMatchRegularExpression('/[<>\'"\n]/', (string) $rec->reason);
        $this->assertStringStartsWith('scriptalert(x)script Bad phone', (string) $rec->reason);
        $this->assertStringNotContainsString('leak-me', json_encode($run->path) . json_encode($run->events));
        $this->assertSame('Post to Hooks failed: HTTP 422 (' . $rec->reason . ')', $this->webhookStep($run)['note']);
    }

    public function test_s_321_4_6_a_redirect_is_not_followed_and_counts_as_a_failure(): void
    {
        $id = $this->hooks();
        $this->hookAnswers = [[302, '']];
        $run = $this->go($this->webhookGraph($id));

        $this->assertCount(1, $this->hookSeen);
        $this->assertSame(['failed', 'Post to Hooks failed: HTTP 302'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
    }

    public function test_s_321_4_7_a_saved_destination_in_telesms_format_posts_the_telesms_payload_to_its_own_url(): void
    {
        $id = $this->hooks('telesms', 'https://hooks.example.com/telesms', 'Second TeleSMS');
        $this->hookAnswers = [[200, ['status' => 'duplicate']]];
        $run = $this->go($this->webhookGraph($id));
        $row = MacroOutput::sole()->fresh();

        $this->assertSame(app(TelesmsOrders::class)->payload($row), $this->hookPosts()[0]->data());
        $this->assertSame('https://hooks.example.com/telesms', $this->hookPosts()[0]->url());
        $this->assertSame('next', $this->webhookStep($run)['port']);
        $this->assertSame('sent', $this->record((int) $row->id, $id)->state);
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row)); // the built-in TeleSMS guard is its own
    }

    // ---- S-321.5 Safety at send time ----

    public function test_s_321_5_1_a_host_that_now_resolves_to_a_private_address_is_refused_at_send_time(): void
    {
        $id = $this->hooks();
        $this->existing(['TIMESTAMP' => '10:10 23-10-2026']);
        foreach (['10.1.2.3', '127.0.0.1', '169.254.169.254', '192.168.0.10', '172.16.4.4', '100.64.0.1', '0.0.0.0', '::1', 'fe80::1', 'fd00::5', '::ffff:127.0.0.1'] as $ip) {
            $this->dns['hooks.example.com'] = ['93.184.216.34', $ip];
            $run = $this->go($this->webhookGraph($id, upload: false), runId: 'r' . md5($ip));
            $this->assertSame('failed', $this->webhookStep($run)['port'], $ip);
            $this->assertStringStartsWith('Post to Hooks refused: ', $this->webhookStep($run)['note'], $ip);
        }
        $this->dns['hooks.example.com'] = []; // no longer resolves
        $run = $this->go($this->webhookGraph($id, upload: false), runId: 'nodns');
        $this->assertSame('failed', $this->webhookStep($run)['port']);
        $this->assertSame([], $this->hookSeen);
    }

    public function test_s_321_5_2_keys_are_never_logged_or_put_in_the_run(): void
    {
        $logged = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($e) use (&$logged) {
            $logged[] = $e->message . json_encode($e->context);
        });
        $id = $this->hooks();
        $this->hookAnswers = [[500, ['message' => 'nope']]];
        $run = $this->go($this->webhookGraph($id));
        $this->go($this->webhookGraph('telesms', upload: false), runId: 'x');

        $all = implode("\n", $logged) . json_encode($run->path) . json_encode($run->events) . json_encode(DB::table('chatbot_events')->get());
        $this->assertStringNotContainsString(self::HOOK_KEY, $all);
        $this->assertStringNotContainsString(self::KEY, $all);
        $this->assertStringNotContainsString(self::HOOK_KEY, json_encode(DB::table('page_settings')->pluck('value')));
    }

    // ---- S-321.6 Unchanged ----

    public function test_s_321_6_3_a_step_whose_destination_was_deleted_goes_to_failed_with_destination_missing(): void
    {
        $id = $this->hooks();
        app(WebhookDestinations::class)->delete($id, null);

        $run = $this->go($this->webhookGraph($id));
        $this->assertSame(['failed', 'Destination missing'], [$this->webhookStep($run)['port'], $this->webhookStep($run)['note']]);
        $this->assertSame('n4', $run->path[count($run->path) - 1]['node']);

        $unknown = $this->go($this->webhookGraph('d0000beef', upload: false), runId: 'u');
        $this->assertSame(['failed', 'Destination missing'], [$this->step($unknown, 'n6')['port'], $this->step($unknown, 'n6')['note']]);
        $this->assertSame([], $this->hookPosts());
    }

    public function test_s_321_6_1_a_page_with_the_switch_on_and_no_step_is_sent_exactly_as_before(): void
    {
        $this->go($this->uploadGraph());
        $row = MacroOutput::sole();
        $this->assertSame(TelesmsOrders::WAITING, $this->state($row));
        $this->travel(TelesmsOrders::backstopSeconds() + 1)->seconds();
        $this->sendJobs();

        $this->assertCount(1, $this->posts());
        $this->assertSame('sent', $this->state($row));
        $this->assertSame(0, DB::table('flow_webhook_sends')->count());
    }
}
