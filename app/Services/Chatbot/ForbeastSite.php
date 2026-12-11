<?php

namespace App\Services\Chatbot;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Ang site na ito bilang "site system" ng Forbeast: ang Forbeast ang may talaan kung aling site (likha o incepxion) ang
 * may-ari ng bawat page. Ang mga tawag dito (GATEWAY_URL + /v1/site/..., Bearer FORBEAST_SITE_KEY) ay ang listahan ng
 * page, ang history, at ang take / request / accept / decline / cancel na may actor. Lahat ng sagot ay untrusted: text lang.
 * Walang key, secret o GATEWAY_URL = hindi naka-link (walang tawag).
 *
 * Dalawang gateway: bawat isa ay may sariling site key at secret (FORBEAST_SITE_*, INCEPXIONBOT_SITE_*). Ang lahat ng
 * tawag ay sa iisang gateway (gateway(): forbeast muna), para iisa ang talaan ng may-ari; ang papasok na tawag
 * (GatewaySiteController) ay tinatanggap mula sa alinmang naka-link.
 */
class ForbeastSite
{
    /** Ang mga partner site: ang listahan ng company (spec 368-1: app_settings company.<slug>.name), slug => pangalan sa screen. */
    public static function sites(): array
    {
        return \App\Support\Company::companies();
    }

    /** Kilalang site ba ang $site (isang company ng listahan)? */
    public static function known(mixed $site): bool
    {
        return is_string($site) && $site !== '' && isset(self::sites()[$site]);
    }
    private const TIMEOUT = 15;
    /** Ang mga kilalang pagtanggi ng Forbeast (ang "error" ng sagot) => ang sinasabi sa screen. Ang iba: ang "message" nila. */
    private const REFUSALS = [
        'unknown_page' => 'Forbeast does not know this page for this site. Reload the list.',
        'unknown_transfer' => 'Forbeast has no such request for this site. It may be gone already; reload the list.',
        'not_owned' => 'This site does not own this page any more. Reload the list.',
        'not_set_up' => 'Forbeast has not finished setting up this site or page, so nothing was changed.',
        'too_many_pending' => 'This page already has 5 pending requests from this site. Cancel one first.',
        'invalid_request' => 'Forbeast did not accept the request. Reload the page and try again.',
        'too_many_requests' => 'Too many requests to Forbeast. Wait a minute and try again.',
    ];

    /**
     * Spec 354: ang mga pagtanggi sa bagong token (POST /v1/site/pages/{id}/token), sa simpleng salita. Ang 404 at 429 ay
     * ayon sa HTTP status kahit iba ang "error"; ang iba: gaya ng REFUSALS.
     */
    private const TOKEN_REFUSALS = [
        'unknown_page' => 'Forbeast does not have this page for this site, so no token was sent.',
        'not_owner' => 'This site is not the owner of this page in Forbeast, so no token was sent. Take or move the page to this site first (Owners).',
        'moving' => 'This page is being moved, or is already getting a new token, right now, so no new token was asked for. Try again in a minute.',
        'not_connected' => 'This page is not connected to Meta in Forbeast, so no token was sent. Reconnect the page in Forbeast first, then try again.',
        'too_many_requests' => 'Too many new token requests for this page: Forbeast allows 3 an hour. Wait, then try again.',
    ];
    private const TOKEN_BY_STATUS = [404 => 'unknown_page', 429 => 'too_many_requests'];
    /**
     * Amendment 354-1: ang GET /v1/site/transfers ay may mga record din ng bagong token (direction "token", from null, to =
     * ang site na ito). Hindi ito paglipat: "New token from incepxionbot" ang tawag sa screen.
     */
    public const TOKEN_DIRECTION = 'token';
    public const TOKEN_RECORD = 'New token from incepxionbot';

    /** May naka-link na gateway ($gateway: ang gateway na iyon lang): may site key, site secret at URL. */
    public static function linked(?string $gateway = null): bool
    {
        if ($gateway === null) return self::gateway() !== null;
        $c = Gateways::config($gateway);

        return Gateways::valid($gateway) && $c['site_key'] !== '' && $c['site_secret'] !== '' && $c['url'] !== '';
    }

    /** Ang secret na pumipirma sa /api/gateway/site/... ng gateway ('' = hindi naka-link). */
    public static function secret(string $gateway = Gateways::FORBEAST): string
    {
        return self::linked($gateway) ? Gateways::config($gateway)['site_secret'] : '';
    }

    /**
     * Ang gateway ng lahat ng tawag ng site: ang unang naka-link (forbeast muna; incepxionbot kapag ito lang). Iisang talaan ng
     * may-ari: ang listahan, ang take, ang request at ang sagot ay laging sa iisang gateway, kaya hindi nahahati ang mga
     * request sa dalawang talaan. null = walang naka-link.
     */
    public static function gateway(): ?string
    {
        foreach (Gateways::ALL as $g) if (self::linked($g)) return $g;

        return null;
    }

    /**
     * Ang site (company) para sa mga request ng Forbeast na walang sinasabing site: $co kapag company ng listahan, kung hindi
     * ay ang company ng kasalukuyang gawain (spec 368: Company::current(), hindi ang host). Ang screen ay ang "site" ng
     * GET /v1/site/pages ang gamit.
     */
    public static function self(?string $co = null): string
    {
        return \App\Support\Company::valid($co) ? $co : \App\Support\Company::current();
    }

    /** Ang kabilang site ng $site: ang unang ibang company ng listahan ('' kapag wala). */
    public static function other(string $site): string
    {
        foreach (array_keys(self::sites()) as $s) if ($s !== $site) return (string) $s;

        return '';
    }

    public static function label(?string $site): string
    {
        return self::sites()[(string) $site] ?? (string) $site;
    }

    /** Ang phrase na tina-type ng CEO: "TAKE <page> TO <SITE>" o "TRANSFER <page> TO <SITE>" (ang site na pupuntahan). */
    public static function phrase(string $verb, string $page, string $toSite): string
    {
        return $verb . ' ' . self::squash($page) . ' TO ' . mb_strtoupper(self::label($toSite));
    }

    public static function squash(string $text): string
    {
        return preg_replace('/\s+/u', ' ', trim($text));
    }

    /** @return array{ok: bool, status: int, body: array, error: ?string} */
    public function pages(): array
    {
        return $this->call('GET', '/v1/site/pages');
    }

    /** @return array{ok: bool, status: int, body: array, error: ?string} */
    public function history(string $metaPageId): array
    {
        return $this->call('GET', '/v1/site/transfers', ['page' => $metaPageId]);
    }

    /** @return array{ok: bool, status: int, body: array, error: ?string} */
    public function take(string $metaPageId, string $actor, string $phrase): array
    {
        return $this->call('POST', '/v1/site/pages/' . rawurlencode($metaPageId) . '/take', ['actor' => $actor, 'phrase' => $phrase]);
    }

    /** @return array{ok: bool, status: int, body: array, error: ?string} */
    public function request(string $metaPageId, string $actor, string $phrase): array
    {
        return $this->call('POST', '/v1/site/pages/' . rawurlencode($metaPageId) . '/transfers', ['actor' => $actor, 'phrase' => $phrase]);
    }

    /**
     * Spec 354: humingi ng bagong token ng page (202 {ok:true}); ang token mismo ay darating sa adopt na mode token, hindi
     * dito. Ang pagtanggi ay nasa TOKEN_REFUSALS.
     * @return array{ok: bool, status: int, body: array, error: ?string}
     */
    public function newToken(string $metaPageId, string $actor): array
    {
        $res = $this->call('POST', '/v1/site/pages/' . rawurlencode($metaPageId) . '/token', ['actor' => $actor]);
        if ($res['ok'] || $res['status'] === 0) return $res;
        $code = is_string($res['body']['error'] ?? null) && isset(self::TOKEN_REFUSALS[$res['body']['error']]) ? $res['body']['error'] : (self::TOKEN_BY_STATUS[$res['status']] ?? null);

        return $code === null ? $res : ['error' => self::TOKEN_REFUSALS[$code] . ' (HTTP ' . $res['status'] . ')'] + $res;
    }

    /**
     * accept (may phrase), decline o cancel ng isang request.
     * @return array{ok: bool, status: int, body: array, error: ?string}
     */
    public function answer(string $transferId, string $verb, string $actor, ?string $phrase = null): array
    {
        return $this->call('POST', '/v1/site/transfers/' . rawurlencode($transferId) . '/' . $verb, ['actor' => $actor] + ($phrase !== null ? ['phrase' => $phrase] : []));
    }

    /**
     * Ang totoong reply time ng isang araw sa orasan ng Meta (customer sent → sagot namin sent), kada oras, mula sa
     * Forbeast. $timeout: segundo, para hindi maghintay nang matagal ang screen.
     * @return array{ok: bool, status: int, body: array, error: ?string}
     */
    public function replySpeed(string $date, ?string $pageId, int $timeout): array
    {
        return $this->call('GET', '/v1/site/reply-speed', ['date' => $date] + ($pageId !== null ? ['page_id' => $pageId] : []), $timeout);
    }

    /** @return array{ok: bool, status: int, body: array, error: ?string} */
    private function call(string $method, string $path, array $data = [], int $timeout = self::TIMEOUT): array
    {
        $gw = self::gateway();
        if ($gw === null) return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'This site is not linked to Forbeast.'];
        $c = Gateways::config($gw);
        try {
            $http = Http::withToken($c['site_key'])->acceptJson()->connectTimeout(min(5, $timeout))->timeout($timeout);
            /** @var Response $res */
            $res = $method === 'GET' ? $http->get($c['url'] . $path, $data) : $http->post($c['url'] . $path, $data);
        } catch (ConnectionException) {
            return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'Forbeast did not answer.'];
        } catch (Throwable $e) {
            report($e);
            return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'Forbeast did not answer.'];
        }
        $body = is_array($res->json()) ? $res->json() : [];
        if ($res->successful()) return ['ok' => true, 'status' => $res->status(), 'body' => $body, 'error' => null];
        $code = is_string($body['error'] ?? null) ? $body['error'] : '';
        if (isset(self::REFUSALS[$code])) return ['ok' => false, 'status' => $res->status(), 'body' => $body, 'error' => self::REFUSALS[$code] . ' (HTTP ' . $res->status() . ')'];
        $msg = is_scalar($body['message'] ?? null) ? mb_substr(trim((string) $body['message']), 0, 200) : '';

        return ['ok' => false, 'status' => $res->status(), 'body' => $body,
            'error' => ($msg !== '' ? 'Forbeast said "' . $msg . '"' : 'Forbeast refused it') . ' (HTTP ' . $res->status() . ').'];
    }
}
