<?php

namespace App\Services\OrderEncode;

use App\Jobs\SendPurchaseEvent;
use App\Models\BotcakeChat;
use App\Models\MacroOutput;
use App\Models\PageSetting;
use App\Services\Chatbot\GatewayProvider;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\ForbeastSite;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Spec 327: ang bawat bagong order ng chat (LiveOrder::create at insertRaw) ay ipinapadala nang isang beses sa gateway ng page
 * bilang Purchase (POST …/v1/pages/{page_id}/purchase-events, spec 071 ng gateway). Ang gateway ang may Page token at siya ang
 * tumatawag sa Meta. Lahat ay pagkatapos ng commit, sa sariling job: ang order ay hindi naghihintay at hindi pumapalya dahil dito.
 *
 * Ang estado ay isang row kada order (TABLE). Ang INSERT sa primary key ang bantay sa dobleng queue; ang bawat sulat ay
 * kondisyonal sa dating estado, at ang resulta ng tawag ay pati sa bilang ng subok. Ang next_at ay kung kailan dapat galawin
 * ng sweep ang row, kaya walang job na naghihintay o paulit-ulit na bumabalik sa queue. Ang halaga, oras, page at address ay
 * nakapirmi bago ang unang tawag; ang gateway ang nagtatanggal ng doble ayon sa order_ref, kaya ligtas ang ulit na may
 * parehong laman.
 *
 * Amendment 1: ang 401, 403, 404 at 409 app_not_connected ay sinasagot ng gateway bago ito tumawag sa Meta. Hindi ito subok:
 * naghihintay ang order at maaaring ipadala pagkatapos maayos ang page. Ang attempts ay ang mga tawag lang na maaaring umabot
 * sa Meta (pati ang naputol), kaya ang tanggi pagkatapos ng isa noon ay pangwakas.
 *
 * Walang PSID, pangalan, key, sagot o text ng Meta sa table, log, job o panel. Ang error ay iniuulat ayon sa lugar at klase
 * lang (fault): ang mensahe ng exception ng HTTP o database ay maaaring may laman ng tawag.
 */
class PurchaseEvents
{
    public const TABLE = PurchaseEventsTable::NAME;
    public const PROVIDER = 'meta';
    public const KEY = 'purchase_events';

    public const WAITING = 'waiting';
    /** Naka-pause ang page: hinihintay ang sweep; ang next_at ay ang 6 na araw na hangganan. */
    public const PAUSED = 'paused';
    public const QUEUED = 'queued';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const SETUP = 'failed:setup';
    public const OFF = 'skipped:off';
    public const NO_GATEWAY = 'skipped:no_gateway';
    public const NO_VALUE = 'skipped:no_value';
    /** Ang mga estadong maaari pang tumawag. */
    public const OPEN = [self::QUEUED, self::WAITING, self::PAUSED, self::SENDING];
    public const STATES = [self::SENT, ...self::OPEN, self::SETUP, self::FAILED, self::NO_VALUE, self::NO_GATEWAY, self::OFF];

    /** Ang mga tapos na estadong problema (may failed_at). Ang tinanggihang naghihintay ay may failed_at din. */
    private const PROBLEMS = [self::SETUP, self::FAILED, self::NO_GATEWAY];

    /** Segundo mula sa pagkagawa ng row: ang mga ulit na tingin sa COD. */
    public const VALUE_CHECKS = [60, 300, 900, 3600];
    /** Segundo pagkatapos ng una, ikalawa, … na subok. */
    public const RETRIES = [60, 300, 1800, 7200, 21600, 43200];
    /** 6 na araw: may palugit sa 7 araw ng gateway. */
    public const MAX_AGE = 518400;
    private const MAX_RETRY_AFTER = 3600;

    private const CONNECT_SECONDS = 5;
    private const CALL_SECONDS = 60;
    /** Dalawang tawag lang nang sabay sa site; ang lock ay mas mahaba sa timeout ng job (90 s) at nag-e-expire. */
    public const PLACES = 2;
    public const PLACE_SECONDS = 120;
    private const BUSY_SECONDS = 60;
    private const CACHE_DOWN_SECONDS = 300;
    /** Ang queued na walang nakagalaw nang ganito katagal ay nawalan ng job; ang sending ay naputol. */
    private const LOST_SECONDS = 1800;
    private const STALE_SECONDS = 600;
    private const SWEEP_LIMIT = 200;
    /** Ilang page na tapos na ang pause ang sinusubukan kada takbo ng sweep (isang order bawat isa). */
    private const TRIALS = 10;

    public const PAUSE_AFTER = 3;
    public const PAUSE_SECONDS = 1800;
    /** Gaano katagal tinatandaan ang bilang at ang pause ng page (mas mahaba sa 6 na araw). */
    private const PAGE_STATE_SECONDS = 604800;

    /** Ang mga code ng Meta na problema sa setup (ang gateway ay nagpapasa ng kahit anong numero ng Meta): permiso, at token. */
    private const META_PERMISSION = [3, 10];
    private const META_TOKEN = [102, 190];
    /** Ang mga tanggi sa setup na sinasagot ng gateway bago ang Meta (401, 403, 404 at 409 app_not_connected). */
    private const REFUSED = 'refused';
    /** Ang mga error_code na problema sa setup ng page (para sa alert). */
    private const SETUP_CODES = ['meta_permission', 'meta_token', 'unauthorized', 'page_kept', 'page_not_found', 'unknown_host', 'app_not_connected',
        'http_401', 'http_403', 'http_404'];
    /** Ang mga code ng gateway na itinatabi; ang iba ay "http_<status>", kaya walang text ng sagot sa table. */
    private const CODES = ['unauthorized', 'page_kept', 'page_not_found', 'unknown_host', 'app_not_connected', 'page_not_connected', 'page_not_sendable', 'in_progress'];
    private const MAX_BODY = 65536;

    private const READY_KEY = 'purchase-events:ready';

    public function __construct(private PageSettings $settings)
    {
    }

    /** Ang tanging pasok mula sa paggawa ng order: hindi kailanman nagpapabagsak nito. Nakapatay ang site = walang ginagawa. */
    public static function created(MacroOutput $row, mixed $pageId): void
    {
        try {
            if (self::since() === null) return;
            DB::afterCommit(function () use ($row, $pageId) {
                try {
                    app(self::class)->queue($row, $pageId);
                } catch (Throwable $e) {
                    self::fault('queue', $e);
                }
            });
        } catch (Throwable $e) {
            self::fault('queue', $e);
        }
    }

    /** Ang sweep ng schedule, na hindi rin nagpapabagsak. @return array<string, int> */
    public static function swept(): array
    {
        try {
            return app(self::class)->sweep();
        } catch (Throwable $e) {
            self::fault('sweep', $e);

            return [];
        }
    }

    /** Ang go-live; walang laman, hindi mabasa o sa hinaharap = null = nakapatay. */
    public static function since(): ?Carbon
    {
        $raw = trim((string) config('purchase_events.since'));
        if ($raw === '') return null;
        try {
            $at = Carbon::parse($raw, 'Asia/Manila');
        } catch (Throwable) {
            return null;
        }

        return $at->isFuture() ? null : $at;
    }

    /** Naka-on ba ang page? Ang eksaktong "on" lang. */
    public function on(string $page): bool
    {
        return trim($page) !== '' && strtolower(trim((string) $this->settings->get($page, self::PROVIDER, self::KEY))) === 'on';
    }

    /**
     * Ang reference ng order: ang site key ng ForbeastOrders (order_encode.forbeast.site, o ang site ng app.url), pero walang
     * hula: ang hindi kilala, o ang host na walang eksaktong isang site, ay null = walang ipinapadala.
     */
    public static function ref(int $rowId): ?string
    {
        $site = strtolower(trim((string) config('order_encode.forbeast.site')));
        if ($site === '') {
            $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
            $found = array_values(array_filter(array_keys(ForbeastSite::SITES), fn ($s) => str_contains($host, $s)));
            $site = count($found) === 1 ? $found[0] : '';
        }

        return isset(ForbeastSite::SITES[$site]) ? $site . '-order-' . $rowId : null;
    }

    /**
     * Ang COD bilang eksaktong decimal na text (2 decimal), o null kapag hindi malinaw na isang numero. Walang float.
     * [0-9] at hindi \d: sa /u, ang \d ay tumatanggap ng ibang digit (full-width, Arabic).
     */
    public static function amount(string $raw): ?string
    {
        if (!preg_match('/\A[\s\x{00A0}]*(?:₱|PHP)?[ \x{00A0}]?((?:[1-9][0-9]{0,2}(?:,[0-9]{3})+|[1-9][0-9]*|0))(?:\.([0-9]{1,2}))?[\s\x{00A0}]*\z/iu', $raw, $m)) return null;
        $whole = str_replace(',', '', $m[1]);
        $cents = str_pad($m[2] ?? '', 2, '0');

        return strlen($whole) > 9 || ($whole === '0' && $cents === '00') ? null : $whole . '.' . $cents;
    }

    public static function placeKey(int $n): string
    {
        return 'purchase-events:place:' . $n;
    }

    /** Hanggang kailan naka-pause ang page (Unix); ang lumipas na ay nananatili: isang order muna ang susubukan. */
    public static function pauseKey(string $pageId): string
    {
        return 'purchase-events:pause:' . $pageId;
    }

    private static function failsKey(string $pageId): string
    {
        return 'purchase-events:fails:' . $pageId;
    }

    private static function alertKey(string $pageId): string
    {
        return 'purchase-events:alert:' . $pageId . ':' . now('Asia/Manila')->toDateString();
    }

    /** Buo ang table, pati ang mga index (ang true lang ang tinatandaan, gaya ng TelesmsOrders::ready). */
    public static function ready(): bool
    {
        if (Cache::get(self::READY_KEY)) return true;
        $ok = PurchaseEventsTable::complete();
        if ($ok) Cache::put(self::READY_KEY, true, 600);

        return $ok;
    }

    /** Pagkatapos ng commit: ang row ng estado at ang job ng bagong row. Ang row na binasa lang (hindi kagagawa) ay wala. */
    private function queue(MacroOutput $row, mixed $pageId): void
    {
        $id = (int) $row->id;
        // Ang oras mula sa model sa memory: ang basa mula sa database ay ayon sa time zone ng session nito.
        $at = $row->wasRecentlyCreated ? $row->created_at?->getTimestamp() : null;
        if ($at === null || !self::live($at) || self::ref($id) === null || !self::isId((string) $row->botcake_psid) || !$this->on((string) $row->PAGE)) return;
        $page = trim((string) $pageId, ' ');
        if ($page === '' || $page === '0') $page = $this->pageId((string) $row->PAGE);
        if (!self::isId($page) || !self::ready()) return;

        $value = self::amount((string) $row->COD);
        $made = DB::table(self::TABLE)->insertOrIgnore([
            'macro_output_id' => $id, 'page_id' => $page, 'value' => $value, 'event_time' => $at,
            'created_at' => now(), 'updated_at' => now(),
        ] + ($value === null
            ? ['state' => self::WAITING, 'error_code' => 'no_value', 'next_at' => $at + self::VALUE_CHECKS[0]]
            : ['state' => self::QUEUED, 'error_code' => null, 'next_at' => self::now() + self::LOST_SECONDS]));
        if ($made === 1 && $value !== null) self::dispatch($id);
    }

    /** Isang subok ng job. Ang hindi inaasahang error ay iniuulat; ang row ay gagalawin ulit ng sweep ayon sa next_at. */
    public function run(int $rowId): void
    {
        try {
            if (self::ready()) $this->attempt($rowId);
        } catch (Throwable $e) {
            self::fault('send', $e);
        }
    }

    private function attempt(int $id): void
    {
        $s = DB::table(self::TABLE)->where('macro_output_id', $id)->first();
        if (!$s || $s->state !== self::QUEUED) return;
        $order = MacroOutput::query()->whereKey($id)->first(['id', 'PAGE', 'botcake_psid', 'COD']);
        $page = (string) $order?->PAGE;
        if (!self::live((int) $s->event_time) || ($order && !$this->on($page))) {
            $this->move($s, self::OFF);

            return;
        }
        $ref = self::ref($id);
        $refused = match (true) {
            !$order => 'order_gone',
            self::now() - (int) $s->event_time > self::MAX_AGE => 'too_old',
            $ref === null => 'no_site',
            !self::isId((string) $order->botcake_psid) => 'bad_psid',
            default => null,
        };
        if ($refused !== null) {
            $this->move($s, self::FAILED, ['error_code' => $refused]);

            return;
        }

        $to = GatewayProvider::target($page);
        if ($to === null || !$to['own']) {
            $this->move($s, self::NO_GATEWAY, ['error_code' => 'no_gateway']);

            return;
        }
        // Ang PSID ay sa page na ito lang, at ang address ang pumipili ng Meta app: ang page na nag-iba ng id, o ang tawag na
        // nasimulan na sa ibang address, page o reference, ay hindi na tatawagan. Mas mabuting may kulang kaysa dobleng bilang.
        $current = $this->pageId($page);
        // Unang 8: ang order_ref at page id; huling 8: ang address. Ang tinanggihan bago ang Meta ay ang unang 8 lang ang hawak,
        // kaya puwede itong sumunod sa naitamang address.
        $target = substr(hash('sha256', $ref . "\n" . $s->page_id), 0, 8) . substr(hash('sha256', $to['url']), 0, 8);
        if (($current !== '' && $current !== $s->page_id) || ($s->target !== null && !str_starts_with($target, $s->target))) {
            $this->move($s, self::FAILED, ['error_code' => 'target_changed']);

            return;
        }

        if ($s->value === null) {
            $value = self::amount((string) $order->COD);
            if ($value === null) {
                $this->valueLater($s);

                return;
            }
            if (!$this->move($s, self::QUEUED, ['value' => $value, 'error_code' => null])) return;
            $s->value = $value;
        }

        $this->call($s, $order, $to, $target, (string) $ref);
    }

    /** Hindi pa handa ang COD: ang susunod na tingin, o tapos na pagkatapos ng huli. */
    private function valueLater(object $s): void
    {
        $age = self::now() - (int) $s->event_time;
        foreach (self::VALUE_CHECKS as $check) {
            if ($check <= $age) continue;
            $this->move($s, self::WAITING, ['error_code' => 'no_value', 'next_at' => (int) $s->event_time + $check]);

            return;
        }
        $this->move($s, self::NO_VALUE, ['error_code' => 'no_value']);
    }

    /** Ang puwesto, ang pause ng page, ang pagkuha ng row, ang tawag at ang resulta. */
    private function call(object $s, MacroOutput $order, array $to, string $target, string $ref): void
    {
        $locks = [];
        try {
            try {
                $gate = $this->gate((string) $s->page_id, $locks);
            } catch (Throwable $e) {
                // Walang cache = walang bantay sa dami ng tawag, kaya walang tawag.
                self::fault('limit', $e);
                $this->move($s, self::WAITING, ['next_at' => self::now() + self::CACHE_DOWN_SECONDS]);

                return;
            }
            if ($gate === self::PAUSED) {
                $this->move($s, self::PAUSED, ['next_at' => (int) $s->event_time + self::MAX_AGE]);

                return;
            }
            if ($gate === self::WAITING) {
                $this->move($s, self::WAITING, ['next_at' => self::now() + self::BUSY_SECONDS]);

                return;
            }
            $try = (int) $s->attempts + 1;
            if (!$this->move($s, self::SENDING, ['attempts' => $try, 'target' => $target, 'next_at' => self::now() + self::STALE_SECONDS])) return;
            $s->state = self::SENDING;
            $s->attempts = $try;
            $s->target = $target;

            $answer = $this->post($to, (string) $s->page_id, [
                'psid' => (string) $order->botcake_psid, 'value' => (string) $s->value, 'currency' => 'PHP',
                'event_time' => (int) $s->event_time, 'order_ref' => $ref,
            ]);
            $this->record($s, $answer, $gate === 'trial');
        } finally {
            foreach ($locks as $lock) {
                try {
                    $lock->release();
                } catch (Throwable $e) {
                    self::fault('limit', $e); // nag-e-expire ang lock
                }
            }
        }
    }

    /**
     * Ang puwesto (hindi naghihintay) at ang pause ng page. Pagkatapos ng pause, isang order lang ang sinusubukan: binabasa
     * ulit ang pause sa ilalim ng lock ng page, at inilalagay ang susunod na 30 minuto bago ang tawag. Kaya isang tawag lang
     * kada page kada 30 minuto, anuman ang sagot (pati walang sagot), hanggang may tagumpay na mag-alis ng pause.
     * @param array<int, \Illuminate\Contracts\Cache\Lock> $locks ang mga nakuhang lock
     * @return string go | trial | PAUSED | WAITING (walang puwesto)
     */
    private function gate(string $pageId, array &$locks): string
    {
        $until = Cache::get(self::pauseKey($pageId));
        if ($until !== null && (int) $until > self::now()) return self::PAUSED;
        $place = null;
        for ($i = 1; $i <= self::PLACES && $place === null; $i++) {
            $lock = Cache::lock(self::placeKey($i), self::PLACE_SECONDS);
            if ($lock->get()) $place = $locks[] = $lock;
        }
        if ($place === null) return self::WAITING;
        $until = Cache::get(self::pauseKey($pageId));
        if ($until === null) return 'go';

        $trial = Cache::lock('purchase-events:trial:' . $pageId, self::PLACE_SECONDS);
        if (!$trial->get()) return self::PAUSED;
        $locks[] = $trial;
        $until = Cache::get(self::pauseKey($pageId));
        if ($until === null) return 'go';
        if ((int) $until > self::now()) return self::PAUSED;
        Cache::put(self::pauseKey($pageId), self::now() + self::PAUSE_SECONDS, self::PAGE_STATE_SECONDS);

        return 'trial';
    }

    /**
     * Ang isang tawag, walang redirect at walang ulit.
     * @return ?Response null = walang sagot
     */
    private function post(array $to, string $pageId, array $body): ?Response
    {
        try {
            return Http::withToken($to['key'])->acceptJson()->asJson()->withOptions(Gateways::httpOptions())->withoutRedirecting()
                ->connectTimeout(self::CONNECT_SECONDS)->timeout(self::CALL_SECONDS)
                ->post(GatewayProvider::pageEndpoint($to['url'], $pageId, 'purchase-events'), $body);
        } catch (Throwable) {
            return null; // ang mensahe ng exception ay maaaring may laman ng tawag: hindi iniuulat
        }
    }

    /** Ang resulta: nakasulat lang kapag ang subok na ito pa rin ang hawak ng row. */
    private function record(object $s, ?Response $res, bool $trial): void
    {
        $a = self::read($res);
        $values = ['http_status' => $res?->status(), 'error_code' => $a['code'], 'meta_code' => $a['meta_code'], 'meta_subcode' => $a['meta_subcode']];
        if ($a['result'] === self::REFUSED) {
            // Walang naunang tawag na maaaring umabot sa Meta: hindi ito subok, at naghihintay ang order (ang attempts ay 0 ulit).
            // Kung mayroon, pangwakas na: hindi alam kung naipadala na ang event.
            if ((int) $s->attempts > 1) $this->move($s, self::SETUP, $values);
            else $this->move($s, self::WAITING, ['attempts' => 0, 'target' => substr((string) $s->target, 0, 8), 'failed_at' => self::now(),
                'next_at' => self::now() + self::PAUSE_SECONDS] + $values);
            $this->setupFailed((string) $s->page_id, (string) $a['code'], $trial);

            return;
        }
        if ($a['result'] === 'retry') {
            $gap = self::RETRIES[(int) $s->attempts - 1] ?? null;
            $next = $gap === null ? null : self::now() + max($gap, self::retryAfter($res));
            if ($next === null || $next > (int) $s->event_time + self::MAX_AGE) $this->move($s, self::FAILED, $values);
            else $this->move($s, self::WAITING, ['next_at' => $next, 'failed_at' => null] + $values);

            return;
        }
        $this->move($s, $a['result'], $values + ($a['result'] === self::SENT ? ['sent_at' => now()] : []));
        if ($a['result'] === self::SENT) $this->pageWorks((string) $s->page_id);
        if ($a['result'] === self::SETUP) $this->setupFailed((string) $s->page_id, (string) $a['code'], $trial);
    }

    /**
     * Ang sagot ng gateway (071), na hindi pinagkakatiwalaan: ang HTTP status, error.code, status, meta_code at meta_subcode lang,
     * sinuri ang uri at haba. Ang 200 na may status na "sent" lang ang sent. Ang ibang 2xx ay gaya ng nawalang sagot: ang ulit
     * na may parehong order_ref ay ligtas (ang naipadala na ay sinasagot ng gateway nang hindi tumatawag sa Meta).
     * @return array{result: string, code: ?string, meta_code: ?int, meta_subcode: ?int} result: sent | failed | failed:setup | refused | retry
     */
    private static function read(?Response $res): array
    {
        $out = fn (string $result, ?string $code, ?int $meta = null, ?int $sub = null) => ['result' => $result, 'code' => $code, 'meta_code' => $meta, 'meta_subcode' => $sub];
        if ($res === null) return $out('retry', 'no_answer');

        $http = $res->status();
        $body = $res->body();
        $json = strlen($body) <= self::MAX_BODY ? json_decode($body, true) : null;
        $json = is_array($json) ? $json : [];
        $number = fn (mixed $v): ?int => is_int($v) && $v >= 0 && $v <= 2147483647 ? $v : null;
        [$meta, $sub] = [$number($json['meta_code'] ?? null), $number($json['meta_subcode'] ?? null)];
        $code = is_array($json['error'] ?? null) ? ($json['error']['code'] ?? null) : null;
        $code = in_array($code, self::CODES, true) ? $code : 'http_' . $http;

        if ($http === 200 && ($json['status'] ?? null) === 'sent') return $out(self::SENT, null);
        if ($http >= 200 && $http < 300) return $out('retry', 'not_confirmed');
        if ($http >= 300 && $http < 400) return $out(self::FAILED, 'redirect');
        if ($http === 502 && ($json['status'] ?? null) === 'failed' && $meta !== null) {
            if (in_array($meta, self::META_TOKEN, true)) return $out(self::SETUP, 'meta_token', $meta, $sub);
            if (in_array($meta, self::META_PERMISSION, true) || ($meta >= 200 && $meta <= 299)) return $out(self::SETUP, 'meta_permission', $meta, $sub);
        }
        if ($http === 409 && $code === 'in_progress') return $out('retry', $code);
        // Sa 071, ang key, page at app ay sinusuri bago ang tawag sa Meta, at hindi ipinapasa ang status ng Meta.
        if (in_array($http, [401, 403, 404], true) || ($http === 409 && $code === 'app_not_connected')) return $out(self::REFUSED, $code);
        if ($http === 429 || $http >= 500) return $out('retry', 'http_' . $http, $meta, $sub);

        return $out(self::FAILED, $code, $meta, $sub);
    }

    /** Ang Retry-After (segundo o petsa ng HTTP) na mula 1 segundo hanggang 1 oras; 0 kapag wala o hindi tama. */
    private static function retryAfter(?Response $res): int
    {
        $raw = trim((string) $res?->header('Retry-After'));
        if (preg_match('/\A[0-9]{1,4}\z/', $raw)) $wait = (int) $raw;
        elseif (preg_match('/\A[A-Z][a-z]{2}, [0-9]{2} [A-Z][a-z]{2} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT\z/', $raw)) $wait = (int) strtotime($raw) - self::now();
        else return 0;

        return $wait >= 1 && $wait <= self::MAX_RETRY_AFTER ? $wait : 0;
    }

    /** Gumana ang page: walang pause at 0 ulit ang bilang. */
    private function pageWorks(string $pageId): void
    {
        try {
            Cache::forget(self::failsKey($pageId));
            Cache::forget(self::pauseKey($pageId));
        } catch (Throwable $e) {
            self::fault('pause', $e);
        }
    }

    /**
     * Ikatlong sunod na problema sa setup, o pumalyang subok pagkatapos ng pause: naka-pause ang page, at isang alert kada araw
     * ng Manila. Ang alert ay tanda sa cache lang (ang oras at dahilan ng una sa araw), na binabasa ng banner (alerts): walang
     * row sa page_settings, kaya walang nababasa ang feed ng events, ang failover o ang iba pang bumabasa ng settings.
     */
    private function setupFailed(string $pageId, string $cause, bool $trial): void
    {
        try {
            Cache::add(self::failsKey($pageId), 0, self::PAGE_STATE_SECONDS);
            $n = (int) Cache::increment(self::failsKey($pageId));
            if ($n < self::PAUSE_AFTER && !$trial) return;
            Cache::put(self::pauseKey($pageId), self::now() + self::PAUSE_SECONDS, self::PAGE_STATE_SECONDS);
            Cache::add(self::alertKey($pageId), ['at' => self::now(), 'cause' => $cause], 2 * 86400);
        } catch (Throwable $e) {
            self::fault('pause', $e);
        }
    }

    /**
     * Kada minuto: ang nakapatay ay skipped:off, ang naputol na tawag at ang lampas na sa 6 na araw ay inaayos, saka hanggang
     * 200 ang naka-queue ulit: hanggang kalahati mula sa mga page na tapos na ang pause (isa kada page habang sinusubukan pa,
     * hanggang 10 page kada takbo; kung hindi ay hati-hati), saka ang mga nawalang job, saka ang mga oras na. Ang kondisyonal na UPDATE ang bantay ng dalawang
     * sabay na sweep.
     * @return array{queued: int, freed: int, failed: int, off: int}
     */
    public function sweep(): array
    {
        $out = ['queued' => 0, 'freed' => 0, 'failed' => 0, 'off' => 0];
        if (!self::ready()) return $out;
        $now = self::now();
        if (self::since() === null) {
            $open = DB::table(self::TABLE)->whereIn('state', [self::WAITING, self::PAUSED, self::QUEUED])->limit(self::SWEEP_LIMIT)->pluck('macro_output_id');
            $out['off'] = $this->stop($open->all()) + $this->stop($this->due(self::SENDING, $now, self::SWEEP_LIMIT)->pluck('macro_output_id')->all(), self::SENDING);

            return $out;
        }

        foreach ($this->due(self::SENDING, $now, self::SWEEP_LIMIT) as $s) {
            if ((int) $s->attempts > count(self::RETRIES)) $out['failed'] += (int) $this->move($s, self::FAILED, ['error_code' => 'no_result']);
            else $out['freed'] += (int) $this->move($s, self::WAITING, ['next_at' => $now, 'error_code' => 'no_result', 'failed_at' => null]);
        }
        foreach ($this->due(self::PAUSED, $now, self::SWEEP_LIMIT) as $s) $out['failed'] += (int) $this->move($s, self::FAILED, ['error_code' => 'too_old']);

        $this->stopOffPages($out);
        $left = self::SWEEP_LIMIT;
        $pages = $this->pages(self::PAUSED);
        $half = intdiv(self::SWEEP_LIMIT, 2);
        $trials = self::TRIALS;
        foreach ($pages as $i => $p) {
            if ($half < 1) break;
            $until = Cache::get(self::pauseKey($p->page_id));
            if ($until !== null && (int) $until > $now) continue;
            if ($until !== null) {
                // Isang subok lang kada page: hindi habang may naka-queue o tumatawag pa (hal. abala ang worker).
                if ($trials < 1 || DB::table(self::TABLE)->whereIn('state', [self::QUEUED, self::SENDING])->where('page_id', $p->page_id)->exists()) continue;
                $trials--;
            }
            $share = $until !== null ? 1 : max(1, intdiv($half, count($pages) - $i));
            $rows = DB::table(self::TABLE)->where('state', self::PAUSED)->where('page_id', $p->page_id)->orderBy('macro_output_id')->limit($share)->get();
            foreach ($rows as $s) {
                $n = (int) $this->requeue($s);
                $half -= $n;
                $left -= $n;
                $out['queued'] += $n;
            }
        }
        foreach ([self::QUEUED, self::WAITING] as $state) {
            foreach ($left > 0 ? $this->due($state, $now, $left) : [] as $s) {
                $n = (int) $this->requeue($s);
                $left -= $n;
                $out['queued'] += $n;
            }
        }

        return $out;
    }

    /** Ang page na pinatay habang may naghihintay: skipped:off na ang mga iyon, kahit buksan ulit bago ang susunod na subok. */
    private function stopOffPages(array &$out): void
    {
        $left = self::SWEEP_LIMIT;
        foreach ([self::WAITING, self::PAUSED] as $state) {
            $pages = $this->pages($state);
            $names = MacroOutput::query()->whereKey($pages->pluck('first_id')->all())->pluck('PAGE', 'id');
            foreach ($pages as $p) {
                if ($left < 1) return;
                if (!isset($names[$p->first_id]) || $this->on((string) $names[$p->first_id])) continue;
                $n = $this->stop(DB::table(self::TABLE)->where('state', $state)->where('page_id', $p->page_id)->orderBy('macro_output_id')
                    ->limit($left)->pluck('macro_output_id')->all(), $state);
                $left -= $n;
                $out['off'] += $n;
            }
        }
    }

    /** Ang mga page na may row sa estadong ito, at ang pinakalumang order ng bawat isa. */
    private function pages(string $state): \Illuminate\Support\Collection
    {
        return DB::table(self::TABLE)->where('state', $state)->groupBy('state', 'page_id')->selectRaw('page_id, MIN(macro_output_id) AS first_id')->get();
    }

    private function due(string $state, int $now, int $limit): \Illuminate\Support\Collection
    {
        return DB::table(self::TABLE)->where('state', $state)->where('next_at', '<=', $now)->orderBy('next_at')->limit($limit)->get();
    }

    /** @param array<int, int> $ids @return int ilan ang naging skipped:off */
    private function stop(array $ids, ?string $state = null): int
    {
        if (!$ids) return 0;

        return DB::table(self::TABLE)->whereIn('macro_output_id', $ids)->whereIn('state', $state !== null ? [$state] : [self::WAITING, self::PAUSED, self::QUEUED])
            ->update(['state' => self::OFF, 'next_at' => null, 'failed_at' => null, 'updated_at' => now()]);
    }

    /** Bagong job kung hindi pa nagalaw ang row: ang next_at ay kasama sa bantay, kaya isang sweep lang ang nananalo. */
    private function requeue(object $s): bool
    {
        if (!$this->move($s, self::QUEUED, ['next_at' => self::now() + self::LOST_SECONDS])) return false;
        self::dispatch((int) $s->macro_output_id);

        return true;
    }

    /**
     * Ang palit ng estado, kapag ang row ay gaya pa rin ng nabasa: ang estado at ang bilang ng subok, at ang next_at maliban
     * sa sending. Ang tapos na estado ay walang next_at.
     */
    private function move(object $s, string $to, array $values = []): bool
    {
        if (!in_array($to, self::OPEN, true)) $values += ['next_at' => null, 'failed_at' => in_array($to, self::PROBLEMS, true) ? self::now() : null];
        $q = DB::table(self::TABLE)->where('macro_output_id', $s->macro_output_id)->where('state', $s->state)->where('attempts', $s->attempts);
        // Ang tawag ay kilala sa bilang ng subok nito; ang next_at ng nabasang row ay mula bago ang tawag.
        if ($s->state !== self::SENDING) $q->where('next_at', $s->next_at);

        return $q->update(['state' => $to, 'updated_at' => now()] + $values) === 1;
    }

    private static function dispatch(int $id): void
    {
        try {
            SendPurchaseEvent::dispatch($id);
        } catch (Throwable $e) {
            self::fault('dispatch', $e); // queued pa: ang sweep ang gagawa ulit ng job
        }
    }

    /** Ang botcake.page_id ng page ('' kapag wala). */
    private function pageId(string $page): string
    {
        return trim((string) $this->settings->get($page, 'botcake', 'page_id'));
    }

    private static function live(int $eventTime): bool
    {
        $since = self::since();

        return $since !== null && $eventTime >= $since->getTimestamp();
    }

    /** Isang id ng Meta gaya ng tinatanggap ng gateway (MetaId): 1 hanggang 32 digit; hindi 0. */
    private static function isId(string $id): bool
    {
        return preg_match('/\A[1-9][0-9]{0,31}\z/', $id) === 1;
    }

    private static function now(): int
    {
        return now()->getTimestamp();
    }

    /** Ang error na walang mensahe at walang orihinal na exception: ang lugar at ang klase lang. */
    private static function fault(string $where, Throwable $e): void
    {
        try {
            report(new RuntimeException('Purchase event: ' . $where . ' failed (' . $e::class . ')'));
        } catch (Throwable) {
            // hindi kailanman nagpapabagsak ng order
        }
    }

    // ---- ang panel ----

    /** Ang dahilan sa screen at sa alert ng isang error_code (fixed text lang). */
    public static function cause(string $code): string
    {
        return match ($code) {
            'meta_permission' => 'Meta refused: the app has no permission for this page',
            'meta_token' => 'Meta refused: the page must be reconnected on the gateway',
            'unauthorized' => 'The gateway refused the page key',
            'http_401' => 'The gateway address refused the key (HTTP 401)',
            'http_403' => 'The gateway address refused the call (HTTP 403)',
            'http_404' => 'The gateway address has no purchase events (HTTP 404)',
            'page_kept' => 'This page connection is kept, not used, on the gateway',
            'page_not_found' => 'The gateway does not know this page',
            'unknown_host' => 'The gateway address has no Meta app',
            'app_not_connected' => 'The page is not connected to the Meta app of its address',
            'page_not_connected' => 'The page is not connected on the gateway',
            'page_not_sendable' => 'The page key can only receive on the gateway',
            'no_gateway' => 'The page has no gateway address or no key of its own',
            'target_changed' => 'The page id, address or site changed, so it was not sent again',
            'too_old' => 'Not sent within 6 days',
            'no_answer' => 'The gateway did not answer',
            'not_confirmed' => 'The gateway did not confirm it',
            'no_result' => 'The last call was interrupted',
            'redirect' => 'The gateway address redirects',
            'in_progress' => 'The gateway was still sending it',
            'no_site' => 'The site name is not set',
            'bad_psid' => 'The order has no valid customer id',
            'order_gone' => 'The order row is gone',
            default => preg_match('/\Ahttp_([0-9]{3})\z/', $code, $m) ? 'The gateway answered HTTP ' . $m[1] : 'Other',
        };
    }

    /** Ang mga failure mula $from, kada page at dahilan, pinakabago muna (failed_at: kailan pumalya, hindi kailan ginawa ang order). */
    private static function failures(int $from, int $limit): \Illuminate\Support\Collection
    {
        return DB::table(self::TABLE)->where('failed_at', '>=', $from)->groupBy('page_id', 'error_code')
            ->selectRaw('page_id, error_code, COUNT(*) AS n, MAX(failed_at) AS last_at')->orderByDesc('last_at')->limit($limit)->get();
    }

    /**
     * Ang alert ng bawat page na naka-pause at may tanda ngayong araw ng Manila, para sa banner ng mga problema (ProblemsPanel):
     * isa kada page. Ang since ay ang una sa araw, kaya ang Done ay hanggang sa susunod na araw. Hindi nagpapabagsak ng banner.
     * @return array<int, array{page: string, text: string, since: string}>
     */
    public static function alerts(): array
    {
        try {
            if (self::since() === null || !self::ready()) return [];
            $orders = [];
            foreach (self::failures(now('Asia/Manila')->startOfDay()->getTimestamp(), 500) as $f) {
                if (in_array($f->error_code, self::SETUP_CODES, true)) $orders[$f->page_id] = ($orders[$f->page_id] ?? 0) + (int) $f->n;
            }
            $names = $orders ? BotcakeChat::pageMap() : [];
            $out = [];
            foreach ($orders as $id => $n) {
                $id = (string) $id;
                $mark = Cache::get(self::alertKey($id));
                if (!is_array($mark) || !isset($names[$id]) || Cache::get(self::pauseKey($id)) === null) continue;
                $out[] = ['page' => (string) $names[$id], 'since' => Carbon::createFromTimestamp((int) $mark['at'], 'Asia/Manila')->format('Y-m-d H:i:s'),
                    'text' => 'Purchase events paused (replies are not affected): ' . self::cause((string) $mark['cause']) . '. Orders: ' . $n];
            }

            return $out;
        } catch (Throwable $e) {
            self::fault('banner', $e);

            return [];
        }
    }

    /**
     * Ang mga bilang ng panel, sa cache nang 60 s: ayon sa event_time (oras ng order), huling 7 araw ng Manila kasama ngayon. Ang
     * mga problema ay ayon sa failed_at (kailan pumalya).
     * @return array{since: ?string, pages_on: int, counts: array<string, array{today: int, week: int}>, oldest_wait: ?int, problems: array<int, array{page: string, cause: string, count: int, last: string}>}
     */
    public static function panel(): array
    {
        $numbers = Cache::remember('purchase-events:panel:v1', 60, function () {
            $today = now('Asia/Manila')->startOfDay();
            $from = $today->copy()->subDays(6)->getTimestamp();
            $rows = DB::table(self::TABLE)->whereIn('state', self::STATES)->where('event_time', '>=', $from)->groupBy('state')
                ->selectRaw('state, COUNT(*) AS week, SUM(CASE WHEN event_time >= ? THEN 1 ELSE 0 END) AS today, MIN(event_time) AS oldest', [$today->getTimestamp()])->get()->keyBy('state');
            $counts = [];
            foreach (self::STATES as $s) if (isset($rows[$s])) $counts[$s] = ['today' => (int) $rows[$s]->today, 'week' => (int) $rows[$s]->week];
            $problems = self::failures($from, 50);
            $setting = fn (string $provider, string $key) => PageSetting::where('provider', $provider)->where('key', $key)->where('active', true)
                ->orderBy('id')->limit(2000)->get(['page_name', 'value', 'is_secret']);
            $names = [];
            foreach ($problems->isEmpty() ? [] : $setting('botcake', 'page_id') as $p) $names[trim((string) $p->plainValue())] = (string) $p->page_name;

            return [
                'pages_on' => $setting(self::PROVIDER, self::KEY)->filter(fn ($p) => strtolower(trim((string) $p->plainValue())) === 'on')->count(),
                'counts' => $counts, 'oldest' => $rows->only(self::OPEN)->min('oldest'),
                'problems' => $problems->map(fn ($p) => ['page' => $names[$p->page_id] ?? 'Unknown page', 'cause' => self::cause((string) $p->error_code), 'count' => (int) $p->n,
                    'last' => Carbon::createFromTimestamp((int) $p->last_at, 'Asia/Manila')->format('Y-m-d H:i')])->all(),
            ];
        });

        return ['since' => self::since()?->setTimezone('Asia/Manila')->format('Y-m-d H:i'), 'pages_on' => $numbers['pages_on'], 'counts' => $numbers['counts'],
            'oldest_wait' => $numbers['oldest'] === null ? null : max(0, self::now() - (int) $numbers['oldest']), 'problems' => $numbers['problems']];
    }
}
