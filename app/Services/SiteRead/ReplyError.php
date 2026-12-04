<?php

namespace App\Services\SiteRead;

/**
 * Spec 354 section 4: a stored chatbot_replies.error becomes one fixed reason and at most two numbers. The stored text
 * itself never leaves the site: it can quote a provider, an exception or a customer's ID.
 *
 * Each pattern matches the start of a template this app writes (or the whole sentence where the app always writes the
 * same one). The writers, in the order tried:
 * - replies_off: BotcakeOutbox::SWITCHED_OFF.
 * - no_token: BotcakeOutbox::NO_TOKEN.
 * - gateway_not_set_up: GatewayProvider::notSetUp() for each gateway.
 * - app_not_connected: GatewayProvider::outcome() on the gateway's 409 app_not_connected.
 * - customer_unreachable: CustomerReach::skipReason().
 * - gateway_held: SendStatus::error() and GatewayProvider::outcome() carrying the gateway's "held: <reason>".
 * - gateway_no_answer: GatewayProvider::outcome() at HTTP 0, BotcakeSendQueue::noAnswer() for a gateway.
 * - gateway_refused: GatewayProvider::outcome() ("Gateway said …", "Gateway refused it …") and SendStatus::error()
 *   ("Forbeast could not send…", "Forbeast sent n of m…"), including the gateway's "unreachable: …" answers.
 * - botcake_refused: BotcakeOutbox::outcome() ("Botcake said …", "Botcake refused it …").
 * - google_refused: BotcakeOutbox::appendRow().
 * Everything else non-empty is unknown, e.g. "Botcake did not answer (HTTP 0)" or "Error: <exception>".
 */
final class ReplyError
{
    public const REASONS = ['replies_off', 'no_token', 'gateway_not_set_up', 'app_not_connected', 'customer_unreachable', 'gateway_held',
        'gateway_no_answer', 'gateway_refused', 'botcake_refused', 'google_refused', 'unknown'];
    /** Only these carry the Meta or Botcake code of the first "(#n)". */
    private const WITH_CODE = ['customer_unreachable', 'botcake_refused', 'gateway_refused'];
    /** The "(HTTP n)" this app appends after any quoted provider text, at the very end. */
    private const HTTP_TAIL = ' \(HTTP ([0-9]{1,6})\)$';

    /** @return array{0: ?string, 1: ?int, 2: ?int} reason, http, code */
    public static function of(?string $error): array
    {
        if ($error === null || $error === '') return [null, null, null];
        [$reason, $http] = self::classify($error);
        $code = null;
        if (in_array($reason, self::WITH_CODE, true) && preg_match('/\(#([^)]*)\)/', $error, $m) && preg_match('/^[0-9]{1,5}$/D', $m[1])) {
            $code = (int) $m[1];
        }
        if ($http !== null && $http !== 0 && ($http < 100 || $http > 599)) $http = null;

        return [$reason, $http, $code];
    }

    /** @return array{0: string, 1: ?int} */
    private static function classify(string $s): array
    {
        $tail = fn (): ?int => preg_match('/' . self::HTTP_TAIL . '/Du', $s, $m) ? (int) $m[1] : null;
        if ($s === 'Replies are switched off') return ['replies_off', null];
        if ($s === 'The page has no Botcake token.') return ['no_token', null];
        if ($s === 'Forbeast is not set up (GATEWAY_URL is empty, or no Forbeast token and no GATEWAY_KEY).'
            || $s === 'Incepxionbot is not set up (INCEPXIONBOT_URL is empty, or no Incepxionbot token and no INCEPXIONBOT_KEY).') {
            return ['gateway_not_set_up', null];
        }
        if (preg_match('/^This page is not connected to the [a-z0-9_-]{1,30} Meta app on the gateway \(HTTP 409\)$/D', $s)) return ['app_not_connected', 409];
        if (preg_match('/^Customer can\'t be reached \(#[0-9]{1,7}\) since [0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}$/D', $s)) return ['customer_unreachable', null];
        if (preg_match('/^Forbeast (?:could not send|sent [0-9]+ of [0-9]+): "held: [a-z_]{1,40}"/', $s)) return ['gateway_held', null];
        if (preg_match('/^Gateway said "held: [a-z_]{1,40}"/', $s)) return ['gateway_held', $tail()];
        if (preg_match('/^Gateway did not answer \(HTTP 0\)(?: · .*)?$/Dsu', $s)) return ['gateway_no_answer', 0];
        if (preg_match('/^Gateway (?:said ".*"|refused it)' . self::HTTP_TAIL . '/Dsu', $s)) return ['gateway_refused', $tail()];
        if (preg_match('/^Forbeast (?:could not send|sent [0-9]+ of [0-9]+)(?:: ".*")?(?: \(#[0-9]+\))?(?: subcode [0-9]+)?$/Dsu', $s)) return ['gateway_refused', null];
        if (preg_match('/^Botcake (?:said ".*"|refused it)' . self::HTTP_TAIL . '/Dsu', $s)) return ['botcake_refused', $tail()];
        if (str_starts_with($s, 'Google refused the row: ')) return ['google_refused', null];

        return ['unknown', null];
    }
}
