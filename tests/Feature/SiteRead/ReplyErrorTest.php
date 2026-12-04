<?php

namespace Tests\Feature\SiteRead;

use App\Services\Chatbot\BotcakeOutbox;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\CustomerReach;
use App\Services\Chatbot\GatewayProvider;
use App\Services\Chatbot\SendStatus;
use App\Services\SiteRead\ReplyError;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 354, case 354.15: every code path that writes chatbot_replies.error gives the right reason, built here with the
 * writers' own constants and functions so a change of wording breaks this test; near-matches, the numbers' limits, and
 * no error text, ID, token, link, SQL or JSON in the response or the log.
 */
class ReplyErrorTest extends SiteReadTestCase
{
    private static function sendStatus(array $s): string
    {
        $m = new \ReflectionMethod(SendStatus::class, 'error');

        return $m->invoke(null, $s + ['sent_count' => 0, 'message_count' => 1, 'error' => null, 'error_code' => null, 'error_subcode' => null]);
    }

    public function test_354_15_every_writer_template_maps_to_its_reason(): void
    {
        $cases = [
            [BotcakeOutbox::SWITCHED_OFF, ['replies_off', null, null]],
            [BotcakeOutbox::NO_TOKEN, ['no_token', null, null]],
            [GatewayProvider::notSetUp('forbeast'), ['gateway_not_set_up', null, null]],
            [GatewayProvider::notSetUp('incepxionbot'), ['gateway_not_set_up', null, null]],
            [GatewayProvider::outcome(['http' => 409, 'body' => ['error' => ['code' => 'app_not_connected']]], 'k', 'incepxion')['error'] ?? '', ['app_not_connected', 409, null]],
            [CustomerReach::REASON . ' (#551) since 2026-12-01 10:00', ['customer_unreachable', null, 551]],
            [self::sendStatus(['status' => 'failed', 'error' => 'held: page_restricted']), ['gateway_held', null, null]],
            [self::sendStatus(['status' => 'failed', 'error' => 'held: reconnect_needed', 'error_code' => 10]), ['gateway_held', null, null]],
            [self::sendStatus(['status' => 'partial', 'sent_count' => 1, 'message_count' => 2, 'error' => 'held: page_restricted']), ['gateway_held', null, null]],
            [GatewayProvider::outcome(['http' => 423, 'body' => ['message' => 'held: page_restricted']], 'k')['error'], ['gateway_held', 423, null]],
            [GatewayProvider::outcome(['http' => 0, 'body' => null], 'k')['error'], ['gateway_no_answer', 0, null]],
            [GatewayProvider::outcome(['http' => 0, 'body' => null, 'no_answer' => ['curl_errno' => 28, 'curl_error' => 'Operation timed out after 10000 ms', 'connect_time' => 0.01, 'total_time' => 10.0]], 'k')['error'], ['gateway_no_answer', 0, null]],
            [BotcakeSendQueue::noAnswer('forbeast'), ['gateway_no_answer', 0, null]],
            [GatewayProvider::outcome(['http' => 400, 'body' => ['message' => '(#100) Invalid parameter']], 'k')['error'], ['gateway_refused', 400, 100]],
            [GatewayProvider::outcome(['http' => 502, 'body' => []], 'k')['error'], ['gateway_refused', 502, null]],
            [GatewayProvider::outcome(['http' => 409, 'body' => ['error' => ['code' => 'other']]], 'k')['error'], ['gateway_refused', 409, null]],
            [self::sendStatus(['status' => 'failed', 'error' => 'sendMessage failed (code 10, subcode 1893063)', 'error_code' => 10, 'error_subcode' => 1893063]), ['gateway_refused', null, 10]],
            [self::sendStatus(['status' => 'failed', 'error' => 'unreachable: window_closed']), ['gateway_refused', null, null]],
            [self::sendStatus(['status' => 'failed']), ['gateway_refused', null, null]],
            [self::sendStatus(['status' => 'partial', 'sent_count' => 1, 'message_count' => 3, 'error' => 'x', 'error_code' => 2018001]), ['gateway_refused', null, null]],
            [BotcakeOutbox::outcome(['http' => 400, 'body' => ['message' => "(#551) This person isn't available right now."]])['error'], ['botcake_refused', 400, 551]],
            [BotcakeOutbox::outcome(['http' => 500, 'body' => []])['error'], ['botcake_refused', 500, null]],
            [BotcakeOutbox::outcome(['http' => 200, 'body' => ['success' => false, 'message' => '(#10) outside window']])['error'], ['botcake_refused', 200, 10]],
            ['Google refused the row: The caller does not have permission (SQL select * from x where psid = 24680135791113)', ['google_refused', null, null]],
            [BotcakeOutbox::outcome(['http' => 0, 'body' => null])['error'], ['unknown', null, null]],
            [BotcakeSendQueue::noAnswer('botcake'), ['unknown', null, null]],
            ['The bot was paused before the send went out', ['unknown', null, null]],
            ['The send pool did not send it in time', ['unknown', null, null]],
            ['Error: SQLSTATE[23000] insert into chatbot_replies values (24680135791113)', ['unknown', null, null]],
        ];
        foreach ($cases as $i => [$error, $want]) $this->assertSame($want, ReplyError::of($error), "#$i " . $error);
        $this->assertSame([null, null, null], ReplyError::of(null));
        $this->assertSame([null, null, null], ReplyError::of(''));
    }

    public function test_354_15_near_matches_and_text_around_fixed_sentences_are_unknown(): void
    {
        foreach (['Replies are switched off.', ' Replies are switched off', 'Replies are switched off!', 'replies are switched off',
            'The page has no Botcake token', 'The page has no Botcake token. Really', 'Forbeast is not set up', 'Forbeast is not set up (anything).',
            'x Botcake said "a" (HTTP 400)', 'Botcake says "a" (HTTP 400)', 'Botcake said "a"', 'Botcake said "a" (HTTP 400) more', 'Gateway said "a" (HTTP)',
            'Customer can\'t be reached', 'Customer can\'t be reached (#551)', 'Gateway did not answer', 'Gateway did not answer (HTTP 1)',
            'This page is not connected to the forbeast Meta app on the gateway', 'Google refused', 'held: page_restricted', 'Forbeast could not', 'Forbeast sent'] as $s) {
            $this->assertSame('unknown', ReplyError::of($s)[0], $s);
            $this->assertSame([null, null], array_slice(ReplyError::of($s), 1), $s);
        }
    }

    public function test_354_15_http_values_and_codes_have_their_limits(): void
    {
        foreach ([0 => 0, 99 => null, 100 => 100, 599 => 599, 600 => null, 1000 => null] as $http => $want) {
            $this->assertSame($want, ReplyError::of('Botcake refused it (HTTP ' . $http . ')')[1], (string) $http);
        }
        $this->assertSame(['gateway_no_answer', 0, null], ReplyError::of('Gateway did not answer (HTTP 0)'));
        // An "(HTTP n)" inside the quoted provider text is never read; only the app's own one at the end.
        $this->assertSame(['botcake_refused', 400, null], ReplyError::of('Botcake said "upstream (HTTP 503)" (HTTP 400)'));
        $this->assertSame(['botcake_refused', 400, 12345], ReplyError::of('Botcake said "(#12345) x" (HTTP 400)'));
        $this->assertSame(['botcake_refused', 400, null], ReplyError::of('Botcake said "(#123456) x" (HTTP 400)'));
        $this->assertSame(['botcake_refused', 400, 10], ReplyError::of('Botcake said "(#10) then (#551)" (HTTP 400)'), 'the first code');
        $this->assertSame(['botcake_refused', 400, null], ReplyError::of('Botcake said "(#abc) then (#551)" (HTTP 400)'), 'an invalid first code: none');
        $this->assertSame(['botcake_refused', 400, null], ReplyError::of('Botcake said "no code" (HTTP 400)'));
        // Codes only for the three reasons that carry one.
        $this->assertSame(['gateway_held', null, null], ReplyError::of('Forbeast could not send: "held: page_restricted" (#2022)'));
        $this->assertSame(['unknown', null, null], ReplyError::of('Error: (#551) (HTTP 400)'));
    }

    #[DataProvider('sites')]
    public function test_354_15_no_error_text_reaches_the_response_or_the_log(string $site): void
    {
        $this->onSite($site);
        $logs = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Log\Events\MessageLogged::class, function ($m) use (&$logs) {
            $logs[] = $m->message . json_encode($m->context);
        });
        $markers = 'ID-24680135791113 TOKEN-EAAB-MARKER https://LINK-MARKER.test mail-marker@example.test 0917-MARKER-555 SELECT-MARKER {"raw":"JSON-MARKER"} PROVIDER-MARKER';
        foreach (['Botcake said "' . $markers . '" (HTTP 400)', 'Gateway said "' . $markers . '" (HTTP 502)', 'Forbeast could not send: "' . $markers . '" (#100)',
            'Google refused the row: ' . $markers, 'Error: ' . $markers, $markers] as $error) {
            $this->reply(['status' => 'failed', 'error' => $error, 'raw' => '{"raw":"RAW-MARKER"}']);
        }
        $body = $this->read('replies', 'date=2026-12-05')->assertOk()->getContent();
        foreach (['24680135791113', 'TOKEN-EAAB', 'LINK-MARKER', 'mail-marker', '0917-MARKER', 'SELECT-MARKER', 'JSON-MARKER', 'PROVIDER-MARKER', 'RAW-MARKER', 'Botcake said', 'Gateway said'] as $m) {
            $this->assertStringNotContainsString($m, $body);
            $this->assertStringNotContainsString($m, implode("\n", $logs));
        }
        $reasons = array_column(json_decode($body, true)['data']['rows'], 'error_reason');
        $this->assertSame(['unknown', 'unknown', 'google_refused', 'gateway_refused', 'gateway_refused', 'botcake_refused'], $reasons);
    }
}
