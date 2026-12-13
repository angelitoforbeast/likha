<?php

namespace App\Services\MetaAds;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Ang tawag sa Meta Graph API. Ang token ay nasa Authorization header (hindi sa URL), at ang anumang mensahe ng mali ay
 * nililinis ng clean() bago ibato, para hindi lumabas ang token o secret sa log o sa page.
 */
class Graph
{
    /** Ilang ulit susubukan kapag rate limit (mula spec 374: 80000/80003/80004 lang): 2s, 8s, 32s ang hintay. */
    public const TRIES = 4;

    /**
     * Spec 374: Meta's app-level limits (4 = the app's rolling hour, 17 = user, 32 = page, 613 = calls in an hour). Never
     * asked again here, since every try keeps the app at the limit: thrown at once, so the caller's own handling (retire
     * the token, keep the last good numbers) takes over.
     */
    public const APP_LIMIT_CODES = [4, 17, 32, 613];

    /** Spec 374: Meta's usage headers, read on every answer; the highest percentage per header per minute is kept. */
    public const USAGE_HEADERS = ['x-app-usage' => 'app', 'x-business-use-case-usage' => 'business', 'x-ad-account-usage' => 'ad_account'];

    /** Spec 374: at this app usage (%) new calls of the app are refused for PAUSE_SECONDS, so the window can cool. */
    public const PAUSE_AT = 90;
    public const PAUSE_SECONDS = 300;

    /**
     * Spec 374: these app-level limit errors start the same pause, with or without a usage header. Not 32 (one page) and
     * not 80000/80003/80004 (one ad account): those limit one object, not the app.
     */
    public const PAUSE_CODES = [4, 17, 613];

    /** Spec 374 cache keys, each followed by the App ID: the usage per minute (+ ".Y-m-d H:i"), the latest minute, the last error, the pause. */
    public const USAGE_KEY = 'meta_ads.graph.usage.';
    public const USAGE_LATEST = 'meta_ads.graph.usage_latest.';
    public const LAST_ERROR = 'meta_ads.graph.last_error.';
    public const PAUSE_KEY = 'meta_ads.graph.paused_until.';

    /** @var array<string, string> spec 374: sha256 of a token => its connection ref, for the error line (never the token) */
    private static array $connectionOf = [];

    /** How many times the sync tries an insights request that failed transiently (code 1/2, 5xx, no answer): waits 2 s, then 8 s. */
    public const TRANSIENT_TRIES = 3;

    /** How many times this client tries a transient error; 1 = not retried (every caller but the ones using retrying()). */
    private int $transientTries = 1;

    /**
     * A copy that tries a transient error (code 1/2, 5xx, no answer) $tries times, waiting 2 s, then 8 s. A copy, not
     * an argument of get(), so get()'s signature stays as it is for the classes that extend this one.
     */
    public function retrying(int $tries = self::TRANSIENT_TRIES): static
    {
        $copy = clone $this;
        $copy->transientTries = max(1, $tries);

        return $copy;
    }

    public function version(): string
    {
        return trim((string) config('services.meta_ads.graph_version')) ?: 'v25.0';
    }

    public function base(): string
    {
        return 'https://graph.facebook.com/' . $this->version();
    }

    /**
     * GET sa isang path (hal. "me/adaccounts") o sa buong URL ng paging.next (graph.facebook.com lang). Ang user token ay
     * may kasamang appsecret_proof, kaya walang silbi ang ninakaw na token kung wala ang app secret. $proof = false para sa
     * app token (debug_token). $tries = 1 at maikling $timeout: isang tawag lang, walang hintay sa rate limit.
     * A transient error is tried again only on a retrying() copy; a permanent error never.
     * @return array ang JSON
     * @throws GraphException
     */
    public function get(string $pathOrUrl, array $query = [], ?string $token = null, bool $proof = true, int $tries = self::TRIES, int $timeout = 120): array
    {
        return $this->send('GET', $pathOrUrl, $query, $token, $proof, $tries, $timeout);
    }

    /**
     * POST to a Graph path with form fields (an async insights report job). Same token header, appsecret_proof, retries
     * and clean() as get(). A full URL is refused: nothing posts to a paging link. @throws GraphException
     */
    public function post(string $path, array $form, string $token, int $tries = self::TRIES, int $timeout = 120): array
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1) throw new GraphException('Not posted: a full URL.');

        return $this->send('POST', $path, $form, $token, true, $tries, $timeout);
    }

    private function send(string $method, string $pathOrUrl, array $query, ?string $token, bool $proof, int $tries, int $timeout): array
    {
        $full = preg_match('#^[a-z][a-z0-9+.-]*://#i', $pathOrUrl) === 1;
        if ($full && !self::isGraphUrl($pathOrUrl)) throw new GraphException('Not followed: a paging link to another host.');
        $url = $full ? $this->stripToken($pathOrUrl) : $this->base() . '/' . ltrim($pathOrUrl, '/');

        $secret = (string) AppConfig::appSecret();
        if ($token !== null && $proof && $secret !== '') {
            $hash = hash_hmac('sha256', $token, $secret);
            // Ang URL ng paging.next ay may sariling query: idinudugtong dito, dahil ang query option ay papalit sa buong query.
            if ($full) $url .= (str_contains($url, '?') ? '&' : '?') . 'appsecret_proof=' . $hash;
            else $query['appsecret_proof'] = $hash;
        }

        $app = self::appKey();
        $rateTry = $transientTry = 0;
        while (true) {
            // Spec 374: the app reported PAUSE_AT % or more, or an app-level limit error, a moment ago; asking now only keeps it at the limit.
            if (($until = self::pausedUntil($app)) !== null) {
                throw new GraphException('Graph error 4: Meta app limit reached: calls paused until '
                    . $until->copy()->timezone('Asia/Manila')->format('g:i A') . '.', 4);
            }
            try {
                $req = Http::timeout($timeout)->acceptJson();
                if ($token !== null) $req = $req->withToken($token);
                // Walang query = null: ang [] ay bumubura sa query ng URL (ang "after" ng paging.next).
                $res = $method === 'POST' ? $req->asForm()->post($url, $query) : $req->get($url, $query ?: null);
            } catch (Throwable $e) {
                // No answer (timeout, connection reset) counts as transient: the same request may be answered next time.
                $res = null;
                $err = new GraphException('Graph request failed: ' . self::clean($e->getMessage()), 0, true);
            }

            if ($res !== null) {
                self::recordUsage($res, $app);
                $json = $res->json();
                if ($res->successful() && is_array($json) && !isset($json['error'])) return $json;

                $code = (int) ($json['error']['code'] ?? 0);
                $err  = new GraphException('Graph error ' . $code . ': ' . self::clean((string) ($json['error']['message'] ?? ('HTTP ' . $res->status()))),
                    $code, (bool) ($json['error']['is_transient'] ?? false), $res->status());
                self::recordError($code, $json['error']['error_subcode'] ?? null, $url, $token, $app);
                if (in_array($code, self::PAUSE_CODES, true)) self::pause($app);
            } else {
                self::recordError(0, null, $url, $token, $app);
            }

            if ($err->rateLimited() && !in_array($err->graphCode, self::APP_LIMIT_CODES, true) && ++$rateTry < $tries) {
                Sleep::for(2 * (4 ** ($rateTry - 1)))->seconds();
                continue;
            }
            if ($err->transient() && ++$transientTry < $this->transientTries) {
                Sleep::for(2 * (4 ** ($transientTry - 1)))->seconds();
                continue;
            }
            throw $err;
        }
    }

    /**
     * Lahat ng data ng isang listahan, sinusundan ang paging.next. Ang next na hindi https://graph.facebook.com ay hindi
     * sinusundan (ang token ay doon lang ipinapadala) at mali ito, para "partial" ang run at hindi tahimik na kulang.
     * $tries / $timeout: gaya ng get(), para sa bawat page (hal. isang subok lang sa loob ng web request).
     */
    public function all(string $path, array $query, string $token, int $tries = self::TRIES, int $timeout = 120): array
    {
        $out  = [];
        $page = $this->get($path, $query, $token, true, $tries, $timeout);
        $seen = [];
        while (true) {
            foreach ($page['data'] ?? [] as $row) $out[] = $row;
            $next = $page['paging']['next'] ?? null;
            // Walang susunod, o pareho ang next (hindi umuusad): tapos na.
            if (!is_string($next) || $next === '' || isset($seen[$next]) || empty($page['data'])) return $out;
            if (!self::isGraphUrl($next)) throw new GraphException('Not followed: a paging link to another host.');
            $seen[$next] = true;
            // A failing page is tried again as that page, so a transient error does not restart the list.
            $page = $this->get($next, [], $token, true, $tries, $timeout);
        }
    }

    /** https at eksaktong host na graph.facebook.com (walang user@, walang ibang port). */
    private static function isGraphUrl(string $url): bool
    {
        $p = parse_url($url);

        return is_array($p) && strtolower($p['scheme'] ?? '') === 'https' && strtolower($p['host'] ?? '') === 'graph.facebook.com'
            && !isset($p['user']) && !isset($p['pass']) && !isset($p['port']);
    }

    /** Ang access_token at appsecret_proof sa URL ng paging.next ay inaalis: sa header / sa dulo ito idinadagdag. */
    private function stripToken(string $url): string
    {
        return preg_replace('/([?&])(access_token|appsecret_proof)=[^&]*(&|$)/', '$1', preg_replace('/([?&])(access_token|appsecret_proof)=[^&]*(&|$)/', '$1', $url));
    }

    /**
     * Spec 374: which connection a token belongs to, so an error line can name it. Only a hash of the token is kept, in
     * this process's memory. Called by Connections::token().
     */
    public static function knowConnection(string $token, ?string $ref): void
    {
        if ($token !== '' && $ref !== null && $ref !== '') self::$connectionOf[hash('sha256', $token)] = $ref;
    }

    /**
     * Spec 374, for the Ad Accounts page: the latest minute's highest usage per header (app, business, ad_account, with
     * minute and at), and the last Graph error (code, subcode, path, connection, at).
     * @return array{usage: ?array, error: ?array}
     */
    public static function status(): array
    {
        $app = self::appKey();
        try {
            return ['usage' => Cache::get(self::USAGE_LATEST . $app), 'error' => Cache::get(self::LAST_ERROR . $app)];
        } catch (Throwable) {
            return ['usage' => null, 'error' => null];
        }
    }

    /** Spec 374: while the app is paused (usage at PAUSE_AT % or more), the time new calls are allowed again. */
    public static function pausedUntil(?string $app = null): ?Carbon
    {
        try {
            $ts = (int) Cache::get(self::PAUSE_KEY . ($app ?? self::appKey()), 0);
        } catch (Throwable) {
            return null;
        }

        return $ts > now()->timestamp ? Carbon::createFromTimestamp($ts) : null;
    }

    /** The usage, the last error and the pause are per Meta app (the site's App ID). */
    private static function appKey(): string
    {
        return (string) (AppConfig::appId() ?? 'none');
    }

    /** Spec 374: the highest percentage of each usage header of this answer, kept per header per minute in the cache. */
    private static function recordUsage(object $res, string $app): void
    {
        $seen = [];
        foreach (self::USAGE_HEADERS as $header => $name) {
            $raw = (string) $res->header($header);
            if ($raw === '') continue;
            $pct = self::highest(json_decode($raw, true), $header === 'x-ad-account-usage' ? ['acc_id_util_pct'] : ['call_count', 'total_cputime', 'total_time']);
            if ($pct !== null) $seen[$name] = $pct;
        }
        if (!$seen) return;

        try {
            $minute = now()->format('Y-m-d H:i');
            $key = self::USAGE_KEY . $app . '.' . $minute;
            $kept = (array) Cache::get($key, []);
            foreach ($seen as $name => $pct) $kept[$name] = max($pct, (float) ($kept[$name] ?? 0));
            Cache::put($key, $kept, 86400);
            Cache::put(self::USAGE_LATEST . $app, ['minute' => $minute, 'at' => now()->timestamp] + $kept, 86400);
            if (($seen['app'] ?? 0) >= self::PAUSE_AT) self::pause($app);
        } catch (Throwable) {
            // A cache that cannot be written must not fail the Graph call.
        }
    }

    /** Spec 374: new calls of this app are refused for PAUSE_SECONDS (a later trigger starts the 5 minutes again). */
    private static function pause(string $app): void
    {
        try {
            Cache::put(self::PAUSE_KEY . $app, now()->addSeconds(self::PAUSE_SECONDS)->timestamp, self::PAUSE_SECONDS);
        } catch (Throwable) {
            // A cache that cannot be written must not fail the Graph call.
        }
    }

    /** The highest of these fields anywhere in a usage header (the business header nests them per business and type). */
    private static function highest(mixed $data, array $fields): ?float
    {
        if (!is_array($data)) return null;
        $max = null;
        foreach ($data as $k => $v) {
            if (is_array($v)) $v = self::highest($v, $fields);
            elseif (!in_array($k, $fields, true) || !is_numeric($v)) continue;
            if ($v !== null) $max = max($max ?? 0.0, (float) $v);
        }

        return $max;
    }

    /**
     * Spec 374: one short line per Graph error: code, subcode, the path (no query, so no token or appsecret_proof) and
     * the connection when known. The last one is kept for the Ad Accounts page.
     */
    private static function recordError(int $code, mixed $subcode, string $url, ?string $token, string $app): void
    {
        $path = preg_replace('#^/v\d+\.\d+(?=/|$)#', '', (string) parse_url($url, PHP_URL_PATH)) ?: '/';
        $conn = $token !== null ? (self::$connectionOf[hash('sha256', $token)] ?? null) : null;
        $sub  = is_numeric($subcode) ? (int) $subcode : null;
        Log::warning('[MetaGraph] error code=' . $code . ' subcode=' . ($sub ?? '-') . ' path=' . $path . ' connection=' . ($conn ?? '-'));

        try {
            Cache::put(self::LAST_ERROR . $app, ['code' => $code, 'subcode' => $sub, 'path' => $path, 'connection' => $conn, 'at' => now()->timestamp], 7 * 86400);
        } catch (Throwable) {
        }
    }

    /** Ang token, secret at code ay tinatanggal sa anumang mensahe. */
    public static function clean(string $msg): string
    {
        $msg = preg_replace('/(access_token|client_secret|fb_exchange_token|input_token|appsecret_proof|code)=[^&\s"\']+/i', '$1=[hidden]', $msg);

        return preg_replace('/\bEA[A-Za-z0-9]{20,}/', '[hidden]', $msg);
    }
}
