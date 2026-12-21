<?php

namespace Tests\Feature\Meta;

use App\Jobs\ProcessMetaWebhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/** Spec 454 S-03 / S-10 / S-14: the server's Meta webhook at one address, fail closed, fast, per entry. */
class MetaWebhookTest extends MetaTestCase
{
    private function handshake(array $q)
    {
        return $this->get('/api/meta/webhook?' . http_build_query($q));
    }

    public function test_S_454_03_1_the_handshake_answers_the_challenge_only_with_the_verify_token(): void
    {
        $this->metaApp();
        $ok = ['hub.mode' => 'subscribe', 'hub.verify_token' => self::VERIFY, 'hub.challenge' => '1158201444'];

        $this->handshake($ok)->assertOk()->assertSeeText('1158201444');
        $this->assertSame('1158201444', $this->handshake($ok)->getContent());
        $this->handshake(['hub.verify_token' => 'wrong'] + $ok)->assertForbidden();
        $this->handshake(['hub.mode' => 'unsubscribe'] + $ok)->assertForbidden();
        $this->handshake(['hub.challenge' => '<script>'] + $ok)->assertForbidden();
        $this->handshake(array_diff_key($ok, ['hub.verify_token' => 1]))->assertForbidden();
    }

    public function test_S_454_03_2_a_signed_delivery_is_200_with_one_job_per_entry_and_no_database_work(): void
    {
        $this->metaApp();
        Queue::fake();
        $body = ['object' => 'page', 'entry' => [
            ['id' => '1001', 'time' => 1, 'messaging' => [self::message('m_1')]],
            ['id' => '1002', 'time' => 1, 'messaging' => [self::message('m_2', 'Hi', [], self::PSID, '1002')]],
        ]];
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->webhook($body)->assertOk()->assertSeeText('EVENT_RECEIVED');

        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        Queue::assertPushed(ProcessMetaWebhook::class, 2);
        Queue::assertPushed(ProcessMetaWebhook::class, fn ($j) => $j->payload['entry'][0]['id'] === '1002' && count($j->payload['entry']) === 1);
    }

    public function test_S_454_03_3_a_missing_wrong_or_other_apps_signature_is_403_and_nothing_is_queued(): void
    {
        $this->metaApp();
        Queue::fake();
        $body = self::delivery([self::message()]);

        $this->webhook($body, null)->assertForbidden();
        $this->webhook($body, 'another-apps-secret')->assertForbidden();
        $this->webhook($body, null, 'sha256=' . str_repeat('0', 64))->assertForbidden();
        $this->webhook($body, null, hash_hmac('sha256', json_encode($body), self::SECRET))->assertForbidden(); // no "sha256=" prefix
        $this->webhook($body, null, 'sha256=' . hash_hmac('sha256', json_encode($body), self::SECRET) . "\n")->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_S_454_10_1_with_no_meta_app_the_webhook_is_403_however_it_is_signed(): void
    {
        Queue::fake();
        $body = self::delivery([self::message()]);

        $this->webhook($body)->assertForbidden();
        $this->webhook($body, '')->assertForbidden();
        $this->handshake(['hub.mode' => 'subscribe', 'hub.verify_token' => '', 'hub.challenge' => '1'])->assertForbidden();
        // Only a secret: no valid app id, still off.
        config(['services.meta_app.app_secret' => self::SECRET, 'services.meta_app.app_id' => 'not-digits']);
        \App\Services\Meta\MetaApp::forget();
        $this->webhook($body)->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_S_454_03_4_malformed_json_is_400_never_500_and_a_non_page_object_is_acknowledged(): void
    {
        $this->metaApp();
        Queue::fake();

        $this->webhook('{"object": "page", "entry": [')->assertStatus(400);
        $this->webhook('"just a string"')->assertStatus(400);
        $this->webhook(['object' => 'instagram', 'entry' => [['id' => '1']]])->assertOk();
        $this->webhook(['object' => 'page', 'entry' => 'nope'])->assertOk();
        Queue::assertNothingPushed();
    }

    public function test_S_454_03_5_a_body_over_the_limit_is_413(): void
    {
        $this->metaApp();
        Queue::fake();
        config(['services.meta_app.max_body_bytes' => 200]);

        $this->webhook(self::delivery([self::message('m_1', str_repeat('a', 300))]))->assertStatus(413);
        Queue::assertNothingPushed();
    }

    public function test_S_454_14_1_five_hundred_deliveries_in_a_row_all_get_200_and_are_queued(): void
    {
        $this->metaApp();
        Queue::fake();

        for ($i = 0; $i < 500; $i++) {
            $this->webhook(self::delivery([self::message('m_burst_' . $i, 'Hi ' . $i)]))->assertOk();
        }

        Queue::assertPushed(ProcessMetaWebhook::class, 500);
    }

    public function test_S_454_03_6_failed_signatures_are_limited_per_ip_but_good_ones_never_count(): void
    {
        $this->metaApp();
        Queue::fake();
        config(['services.meta_app.failed_verifications_per_minute' => 3]);
        $body = self::delivery([self::message()]);

        for ($i = 0; $i < 5; $i++) $this->webhook($body)->assertOk();
        for ($i = 0; $i < 3; $i++) $this->webhook($body, 'forged')->assertForbidden();
        $this->webhook($body, 'forged')->assertStatus(429);
    }

    public function test_S_454_03_8_a_spoofed_forwarded_address_never_gets_a_valid_delivery_refused(): void
    {
        $this->metaApp();
        Queue::fake();
        config(['services.meta_app.failed_verifications_per_minute' => 3]);
        $raw = json_encode(self::delivery([self::message()]));
        $send = function (string $remote, string $sig, ?string $xff = null) use ($raw) {
            $server = ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $remote, 'HTTP_X_HUB_SIGNATURE_256' => $sig] + ($xff !== null ? ['HTTP_X_FORWARDED_FOR' => $xff] : []);

            return $this->call('POST', '/api/meta/webhook', [], [], [], $server, $raw);
        };
        $good = 'sha256=' . hash_hmac('sha256', $raw, self::SECRET);
        $forged = 'sha256=' . hash_hmac('sha256', $raw, 'forged');

        // An attacker floods forged deliveries claiming to be forwarded for Meta's address 173.252.127.1.
        for ($i = 0; $i < 3; $i++) $send('203.0.113.9', $forged, '173.252.127.1')->assertForbidden();
        $send('203.0.113.9', $forged, '173.252.127.1')->assertStatus(429);
        // Meta's real delivery (through the same proxy, the same forwarded address) still goes through.
        $send('203.0.113.9', $good, '173.252.127.1')->assertOk();
        $send('198.51.100.7', $good)->assertOk();
        // The limit is the connecting address's, not the forwarded one's.
        $send('198.51.100.7', $forged, '203.0.113.9')->assertForbidden();
        Queue::assertPushed(ProcessMetaWebhook::class, 2);
    }
}
