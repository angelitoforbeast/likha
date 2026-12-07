<?php

namespace Tests\Feature\Chatblast;

use App\Jobs\SendChatblastMessage;
use App\Models\BotcakeMessage;
use App\Models\PageSetting;
use App\Services\Chatblast;
use App\Services\ChatblastSender;
use App\Services\ChatblastSendError;
use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 359: when Botcake's send_flow answers success:false with "pages_utility_messaging", the same run calls send_flow
 * again right away (no new write or read-back), up to the _all row botcake.chatblast.utility_tries calls (default 3).
 * Every other answer behaves as before. Fake HTTP, as in ChatblastSendTest.
 */
class ChatblastUtilityRetryTest extends ChatblastTestCase
{
    private const REFUSED = ['message' => 'Requires pages_utility_messaging permission to manage the object', 'success' => false];
    private const PERMISSION = "The page's Facebook permission is missing (pages_utility_messaging)";
    private const FLOW_REASON = 'The flow was not sent (HTTP 200)';

    /** The send_flow answers in order (a closure, or [body, http]); after the last one: success:true. */
    private array $flowAnswers = [];
    private array $written = [];
    private int $flowCount = 0; // counted here: a thrown connection error is not in Http::recorded()

    protected function setUp(): void
    {
        parent::setUp();
        $this->page('Page Uno');
        $this->shipped('Page Uno', 'Ana Cruz', 'WB-001', 'psid-a');
        app(Chatblast::class)->build('delivering');
        Http::fake(['botcake.io/api/public_api/v1/pages/*' => fn (Request $req) => $this->botcake($req)]);
    }

    private function botcake(Request $req)
    {
        $path = (string) parse_url($req->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/flows/send_flow')) {
            $this->flowCount++;
            $this->travel(1)->seconds(); // each flow call gets its own time in the steps
            $a = array_shift($this->flowAnswers) ?? [['success' => true], 200];
            return $a instanceof \Closure ? $a() : Http::response($a[0], $a[1]);
        }
        preg_match('#/pages/([^/]+)/customer/([^/]+)/#', $path, $m);
        $who = ($m[1] ?? '') . '|' . ($m[2] ?? '');
        if ($req->method() === 'POST') $this->written[$who] = $req->data()['data'][0]['value'];
        if ($req->method() === 'GET') return Http::response(['success' => true, 'data' => [['custom_field_id' => 7701, 'value' => $this->written[$who] ?? null]]]);

        return Http::response(['success' => true]);
    }

    private function row(): BotcakeMessage
    {
        return BotcakeMessage::where('waybill', 'WB-001')->where('is_test', false)->sole();
    }

    private function send(): BotcakeMessage
    {
        app(ChatblastSender::class)->queue([$this->row()->id], 1);

        return $this->row();
    }

    /** @return array<int, string> the step of every request ("write", "read", "flow") */
    private function calls(): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])
            ->map(fn ($req) => str_ends_with((string) parse_url($req->url(), PHP_URL_PATH), '/flows/send_flow') ? 'flow' : ($req->method() === 'POST' ? 'write' : 'read'))->all();
    }

    private function flowCalls(): int
    {
        return $this->flowCount;
    }

    private function refused(int $n): array
    {
        return array_fill(0, $n, [self::REFUSED, 200]);
    }

    private function setTries(string $value): void
    {
        app(PageSettings::class)->set(ChatblastSetupCheck::ALL_PAGE, 'botcake', ChatblastSender::UTILITY_TRIES_KEY, $value, false, null, true);
    }

    // ---- S-359.1 A refused send goes out on a later try ----

    public function test_S_359_1_refused_once_then_sent_is_sent_with_both_flow_calls_in_the_steps(): void
    {
        $this->flowAnswers = [[self::REFUSED, 200], [['success' => true], 200]];

        $row = $this->send();

        $this->assertSame(['sent', 200], [$row->status, $row->last_http]);
        $this->assertNull($row->reason);
        $this->assertNotNull($row->sent_at);
        $this->assertSame(['write', 'read', 'flow', 'flow'], $this->calls(), 'no new write or read-back: only send_flow again');
        $this->assertSame(['write', 'read', 'flow', 'flow'], array_column($row->steps, 'step'));
        [$first, $second] = [$row->steps[2], $row->steps[3]];
        $this->assertSame([200, 200], [$first['http'], $second['http']]);
        $this->assertStringContainsString('pages_utility_messaging', $first['response']);
        $this->assertStringContainsString('"success":true', $second['response']);
        $this->assertSame($first['request'], $second['request'], 'the same psid and flow');
        $this->assertTrue($second['at'] > $first['at'], 'each call has its own time');
    }

    public function test_S_359_1_refused_twice_then_sent_on_the_third_try(): void
    {
        $this->flowAnswers = [...$this->refused(2), [['success' => true], 200]];

        $row = $this->send();

        $this->assertSame('sent', $row->status);
        $this->assertNotNull($row->sent_at);
        $this->assertSame(['write', 'read', 'flow', 'flow', 'flow'], array_column($row->steps, 'step'));
        $this->assertSame(3, $this->flowCalls());
    }

    // ---- S-359.2 All tries refused ----

    public function test_S_359_2_all_three_tries_refused_is_failed_with_todays_reason_and_label_and_no_fourth_call(): void
    {
        $this->flowAnswers = $this->refused(5); // a fourth call would be refused too: it must not happen

        $row = $this->send();

        $this->assertSame(['failed', self::FLOW_REASON, 200], [$row->status, $row->reason, $row->last_http]);
        $this->assertNull($row->sent_at);
        $this->assertSame(['write', 'read', 'flow', 'flow', 'flow'], array_column($row->steps, 'step'));
        $this->assertSame(3, $this->flowCalls());
        $this->assertSame(self::PERMISSION, ChatblastSendError::label($row->status, (string) $row->reason, $row->steps));
    }

    // ---- S-359.3 Only this refusal is retried ----

    public static function otherRefusals(): array
    {
        return [
            'free messages limit' => [['success' => false, 'message' => 'You have reached the limit of free messages'], "Botcake's free message limit was reached"],
            '#2022'               => [['success' => false, 'message' => '(#2022) This message is sent outside of allowed window'], 'Meta blocked the page from sending (#2022)'],
            '#551'                => [['success' => false, 'message' => "(#551) This person isn't available right now."], 'Meta error (#551)'],
            'no text'             => [['success' => false], 'Other send error'],
        ];
    }

    /** @dataProvider otherRefusals */
    public function test_S_359_3_another_success_false_gets_one_call_as_today(array $body, string $label): void
    {
        $this->flowAnswers = [[$body, 200], [['success' => true], 200]];

        $row = $this->send();

        $this->assertSame(['failed', self::FLOW_REASON], [$row->status, $row->reason]);
        $this->assertSame(1, $this->flowCalls());
        $this->assertSame($label, ChatblastSendError::label($row->status, (string) $row->reason, $row->steps));
    }

    public static function unsure(): array
    {
        $refused = fn (int $http) => [fn () => Http::response(self::REFUSED, $http), $http];

        return [
            'no answer (HTTP 0)'                    => [fn () => throw new ConnectionException('timed out'), 0],
            'HTTP 408'                              => [fn () => Http::response(['message' => 'timeout'], 408), 408],
            'HTTP 500 with the utility text'        => $refused(500),
            'HTTP 502'                              => [fn () => Http::response('Bad gateway', 502), 502],
            '2xx without success, with the text'    => [fn () => Http::response(['message' => 'Requires pages_utility_messaging permission'], 200), 200],
            '2xx with success "false" as a string'  => [fn () => Http::response(['success' => 'false', 'message' => 'Requires pages_utility_messaging permission'], 200), 200],
            '2xx text body with the text'           => [fn () => Http::response('pages_utility_messaging', 200), 200],
        ];
    }

    /** @dataProvider unsure */
    public function test_S_359_3_an_unsure_answer_stays_unknown_after_one_call_and_is_never_retried(\Closure $answer, int $http): void
    {
        $this->flowAnswers = [$answer, [['success' => true], 200]];

        $row = $this->send();

        $this->assertSame('unknown', $row->status);
        $this->assertStringStartsWith('Not sure it was sent (send_flow was called) (HTTP ' . $http . ')', (string) $row->reason);
        $this->assertSame(1, $this->flowCalls());
    }

    public static function authFails(): array
    {
        return ['HTTP 401' => [401], 'HTTP 403' => [403]];
    }

    /** @dataProvider authFails */
    public function test_S_359_3_a_401_or_403_is_token_invalid_as_today(int $http): void
    {
        $this->flowAnswers = [[self::REFUSED, $http], [['success' => true], 200]];

        $row = $this->send();

        $this->assertSame(['failed', 'Token invalid (HTTP ' . $http . '); fix the token on /page-settings'], [$row->status, $row->reason]);
        $this->assertSame(1, $this->flowCalls());
        $this->assertStringStartsWith('invalid', (string) app(PageSettings::class)->get('Page Uno', 'botcake', 'token_status'));
    }

    public function test_S_359_3_a_429_keeps_its_backoff_inside_one_call_and_is_not_a_try(): void
    {
        $this->flowAnswers = [[['message' => 'slow down'], 429], [self::REFUSED, 200], [['success' => true], 200]];

        $row = $this->send();

        $this->assertSame('sent', $row->status);
        $this->assertSame(['write', 'read', 'flow', 'flow'], array_column($row->steps, 'step'));
        $this->assertSame([2, 1], array_column(array_slice($row->steps, 2), 'attempts'), 'the 429 is retried inside the first call');
        $this->assertContains(2.0, $this->clock->sleeps, 'today\'s first backoff');
    }

    // ---- S-359.4 The setting ----

    public function test_S_359_4_the_default_is_three_tries_when_no_row_exists(): void
    {
        $this->assertSame(0, PageSetting::where('page_name', ChatblastSetupCheck::ALL_PAGE)->where('key', ChatblastSender::UTILITY_TRIES_KEY)->count());
        $this->assertSame(3, app(ChatblastSender::class)->utilityTries());
    }

    public function test_S_359_4_a_stored_value_outside_1_to_5_reads_as_the_default(): void
    {
        foreach (['9', '0', 'abc'] as $v) {
            $this->setTries($v);
            $this->assertSame(3, app(ChatblastSender::class)->utilityTries(), $v);
        }
    }

    public function test_S_359_4_the_ceo_saves_1_and_there_is_no_automatic_retry(): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatblast/page-settings/utility-tries', ['tries' => '1'])->assertOk()->assertJsonPath('tries', 1);
        $this->assertSame('1', app(PageSettings::class)->get(ChatblastSetupCheck::ALL_PAGE, 'botcake', ChatblastSender::UTILITY_TRIES_KEY));
        $this->flowAnswers = [[self::REFUSED, 200], [['success' => true], 200]];

        $row = $this->send();

        $this->assertSame(['failed', self::FLOW_REASON], [$row->status, $row->reason]);
        $this->assertSame(1, $this->flowCalls());
    }

    public function test_S_359_4_the_ceo_saves_5_and_up_to_5_calls_are_made(): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatblast/page-settings/utility-tries', ['tries' => 5])->assertOk()->assertJsonPath('tries', 5);
        $this->flowAnswers = $this->refused(7);

        $row = $this->send();

        $this->assertSame('failed', $row->status);
        $this->assertSame(5, $this->flowCalls());
        $this->assertSame(5, count(array_keys(array_column($row->steps, 'step'), 'flow')));
    }

    public static function badTries(): array
    {
        return ['zero' => ['0'], 'six' => ['6'], 'negative' => ['-1'], 'a word' => ['three'], 'a fraction' => ['2.5'], 'empty' => [''], 'missing' => [null], 'an array' => [[3]]];
    }

    /** @dataProvider badTries */
    public function test_S_359_4_a_value_outside_1_to_5_or_not_a_number_is_refused_and_the_old_value_stays(mixed $bad): void
    {
        $this->actingAs($this->user());
        $this->postJson('/chatblast/page-settings/utility-tries', ['tries' => 4])->assertOk();

        $this->postJson('/chatblast/page-settings/utility-tries', $bad === null ? [] : ['tries' => $bad])
            ->assertStatus(422)->assertJsonPath('error', 'Tries of send_flow: a whole number from 1 to 5.');

        $this->assertSame('4', app(PageSettings::class)->get(ChatblastSetupCheck::ALL_PAGE, 'botcake', ChatblastSender::UTILITY_TRIES_KEY));
        $this->assertSame(4, app(ChatblastSender::class)->utilityTries());
    }

    public function test_S_359_4_a_non_ceo_user_cannot_change_it(): void
    {
        $this->navLink('/chatblast/page-settings', ['Marketing']);
        $this->actingAs($this->user('Marketing', 'mkt@example.test'));
        $this->get('/chatblast/page-settings')->assertOk()->assertSee('id="utility-tries"', false)->assertDontSee('id="utility-tries-save"', false);
        $this->postJson('/chatblast/page-settings/utility-tries', ['tries' => 1])->assertForbidden();

        $this->actingAs($this->user('Data Encoder', 'enc@example.test')); // no page settings access at all
        $this->postJson('/chatblast/page-settings/utility-tries', ['tries' => 1])->assertNotFound();

        $this->assertSame(0, PageSetting::where('key', ChatblastSender::UTILITY_TRIES_KEY)->count());
        $this->assertSame(3, app(ChatblastSender::class)->utilityTries());
    }

    public function test_S_359_4_the_setting_is_shown_in_the_setup_box_and_is_not_a_page(): void
    {
        $this->setTries('2');
        $this->actingAs($this->user());

        $html = $this->get('/chatblast/page-settings')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<input[^>]*id="utility-tries"[^>]*value="2"#', $html);
        $this->assertStringContainsString('id="utility-tries-save"', $html);
        $this->assertSame(['flow' => ChatblastSetupCheck::DEFAULTS['flow'], 'field' => 'message', 'template' => 'post_order'], app(ChatblastSetupCheck::class)->names());
        $this->assertNotContains('_all', array_column(app(\App\Services\PageSettingsGrid::class)->build()['rows'], 'key'));
    }

    // ---- S-359.5 Both senders (the pool: ChatblastUtilityRetryPoolTest) ----

    public function test_S_359_5_the_waiting_sender_job_retries(): void
    {
        $this->flowAnswers = [[self::REFUSED, 200], [['success' => true], 200]];
        $id = $this->row()->id;
        BotcakeMessage::whereKey($id)->update(['status' => 'queued']);

        (new SendChatblastMessage($id))->handle(app(ChatblastSender::class));

        $this->assertSame('sent', $this->row()->status);
        $this->assertSame(2, $this->flowCalls());
    }

    public function test_S_359_5_a_manual_retry_of_a_failed_row_gets_its_own_tries(): void
    {
        $this->flowAnswers = $this->refused(3);
        $this->assertSame('failed', $this->send()->status);

        $this->travel(21)->seconds(); // the customer gap
        $this->flowAnswers = [...$this->refused(2), [['success' => true], 200]];
        $row = $this->send();

        $this->assertSame('sent', $row->status);
        $this->assertSame(6, $this->flowCalls());
        $this->assertSame(['write', 'read', 'flow', 'flow', 'flow'], array_column($row->steps, 'step'), 'the new run\'s steps');
    }

    // ---- S-359.6 Test sends ----

    public function test_S_359_6_a_test_send_refused_once_then_sent_is_a_successful_test_and_marks_the_page_ready(): void
    {
        $this->page('Page Dos', '1002', [], false);
        app(PageSettings::class)->set('Page Dos', 'botcake', 'test_psid', 'psid-owner');
        $this->assertNull(app(PageSettings::class)->get('Page Dos', 'botcake', 'test_ok'));
        $this->flowAnswers = [[self::REFUSED, 200], [['success' => true], 200]];

        $test = app(ChatblastSender::class)->sendTestText('Page Dos', 'Hello test', 1);

        $this->assertSame(['sent', true], [$test->status, $test->is_test]);
        $this->assertSame(['write', 'read', 'flow', 'flow'], array_column($test->steps, 'step'));
        $this->assertNotNull(app(PageSettings::class)->get('Page Dos', 'botcake', 'test_ok'), 'the page is marked Ready');
    }

    /** A nav link as on /owner/nav-settings, checked for the given roles. */
    private function navLink(string $url, array $roles): void
    {
        if (!Schema::hasTable('nav_links')) {
            Artisan::call('migrate', ['--path' => 'database/migrations/2026_05_18_140000_create_nav_links_and_visibility_tables.php', '--force' => true]);
        }
        $id = DB::table('nav_links')->insertGetId([
            'key' => 'page_settings_new', 'label' => 'Page Settings', 'route_url' => $url, 'icon' => 'fa-solid fa-link', 'active_pattern' => ltrim($url, '/') . '*',
            'is_active' => true, 'sort_order' => DB::table('nav_links')->count() + 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($roles as $role) {
            DB::table('nav_link_role_visibility')->insert(['nav_link_id' => $id, 'role' => $role, 'is_visible' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
