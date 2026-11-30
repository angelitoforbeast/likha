<?php

namespace App\Services\OrderEncode;

use App\Jobs\SendPurchaseEvent;
use App\Models\BotcakeChat;
use App\Models\MacroOutput;
use App\Models\PageSetting;
use App\Services\Chatbot\GatewayProvider;
use App\Services\Chatbot\Gateways;
use App\Services\Chatbot\ForbeastSite;
use App\Services\Chatbot\ProblemsPanel;
use App\Services\PageSettings;
use Carbon\Carbon;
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
 * kondisyonal sa dating estado. Ang next_at ay kung kailan dapat galawin ng sweep ang row, kaya walang job na naghihintay o
 * paulit-ulit na bumabalik sa queue. Ang halaga, oras, page at reference ay nakapirmi bago ang unang tawag.
 *
 * Amendment 3: hindi inaalis ng Meta ang doble ng ganitong event, kaya mas mabuting may kulang kaysa dobleng bilang. Ang
 * "sending" ay naka-save bago ang bawat tawag. Mula roon, ang napatunayang sagot lang ng mismong subok na iyon ang nagpapalit ng
 * estado; ang lahat ng iba (walang sagot, 429, 5xx, redirect, napatay na job, nawalang sulat) ay failed:unconfirmed: pangwakas, at
 * walang daan na tumatawag ulit. Ang huling dumating na "sent" ng parehong subok lang ang tinatanggap pa. Dalawa lang ang
 * sagot na puwedeng sundan ng isa pang tawag (hawak):
 * - ang tanggi na may kilalang code ng gateway (REFUSALS): sa 071, sinasagot ito bago ang tawag sa Meta;
 * - ang 404 na walang kilalang code (hal. wala pang 071), sa eksaktong parehong address lang. Ipinapalagay nito na walang proxy
 *   na pumapalit ng 404 sa sagot pagkatapos tumawag ng gateway sa Meta.
 * Ang tseke ng doble ng gateway ay dagdag lang: hindi ito inaasahan dito.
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
    /** Hindi tiyak kung nabilang ng Meta: pangwakas, hindi na tatawagan (amendment 3). */
    public const UNCONFIRMED = 'failed:unconfirmed';
    public const OFF = 'skipped:off';
    public const NO_GATEWAY = 'skipped:no_gateway';
    public const NO_VALUE = 'skipped:no_value';
    /** Ang mga estadong maaari pang tumawag. */
    public const OPEN = [self::QUEUED, self::WAITING, self::PAUSED, self::SENDING];
    public const STATES = [self::SENT, ...self::OPEN, self::UNCONFIRMED, self::SETUP, self::FAILED, self::NO_VALUE, self::NO_GATEWAY, self::OFF];

    /** Ang mga tapos na estadong problema (may failed_at). Ang tinanggihang naghihintay ay may failed_at din. */
    private const PROBLEMS = [self::UNCONFIRMED, self::SETUP, self::FAILED, self::NO_GATEWAY];

    /** Segundo mula sa pagkagawa ng row: ang mga ulit na tingin sa COD. */
    public const VALUE_CHECKS = [60, 300, 900, 3600];
    /** 6 na araw: may palugit sa 7 araw ng gateway. */
    public const MAX_AGE = 518400;

    private const CONNECT_SECONDS = 5;
    private const CALL_SECONDS = 60;
    /** Dalawang tawag lang nang sabay sa site; ang lock ay mas mahaba sa timeout ng job (90 s) at nag-e-expire. */
    public const PLACES = 2;
    public const PLACE_SECONDS = 120;
    private const BUSY_SECONDS = 60;
    private const CACHE_DOWN_SECONDS = 300;
    /** Ang queued na walang nakagalaw nang ganito katagal ay nawalan ng job; ang sending ay naputol (failed:unconfirmed). */
    private const LOST_SECONDS = 1800;
    private const STALE_SECONDS = 600;
    private const SWEEP_LIMIT = 200;
    /**
     * Ang dagdag na job ng mga queued: hanggang 50 na hindi pa napapatakbo sa bawat 6 na oras. Walang worker = 50 kada 6 na oras,
     * gaano man karami ang order (hindi binabasa ang haba ng queue). Ang mga naghihintay ay may sariling bahagi ng bawat takbo.
     */
    public const AGAIN_LIMIT = 50;
    public const AGAIN_SECONDS = 21600;
    /** Ang pinakamaraming page at pangalan na binabasa ng isang takbo. */
    private const GROUPS = 1000;
    /** Ilang subok (isa kada page) ang puwedeng nakabinbin sa buong site. */
    private const TRIALS = 10;
    /** Ilang page ang may sariling linya sa banner. */
    private const BANNER_PAGES = 3;

    public const PAUSE_AFTER = 3;
    public const PAUSE_SECONDS = 1800;
    /** Gaano katagal tinatandaan ang bilang at ang pause ng page (mas mahaba sa 6 na araw). */
    private const PAGE_STATE_SECONDS = 604800;

    /** Ang mga code ng Meta na problema sa setup (ang gateway ay nagpapasa ng kahit anong numero ng Meta): permiso, at token. */
    private const META_PERMISSION = [3, 10];
    private const META_TOKEN = [102, 190];
    /**
     * Ang mga tanggi na sa 071 (2e53657b) ay sinasagot bago ang tawag sa Meta: ang code at ang eksaktong status nito
     * (AuthenticateSystem, SendController::sendablePage at hostApp).
     */
    private const REFUSALS = ['unauthorized' => 401, 'page_kept' => 403, 'page_not_found' => 404, 'unknown_host' => 404, 'app_not_connected' => 409];
    /** Ang mga resulta ng sagot na hindi estado: hawak, at kung malaya ang address pagkatapos. */
    private const HELD = 'held';
    private const HELD_HERE = 'held_here';
    /** Ang eksaktong mga key ng 502 ng 071 (PurchaseEvent::toApi). */
    private const FAILED_KEYS = ['status', 'events_received', 'meta_code', 'meta_subcode', 'meta_message', 'fbtrace_id'];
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

    /**
     * Ang go-live: buong ISO 8601 lang (petsa, oras, segundo, at offset o Z), tunay na petsa, at hindi sa hinaharap. Ang iba
     * (hal. "yesterday", petsa lang, walang offset) ay null = nakapatay.
     */
    public static function since(): ?Carbon
    {
        $raw = config('purchase_events.since');
        if (!is_string($raw) || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:Z|[+-]([0-9]{2}):([0-9]{2}))\z/', $raw, $m)) return null;
        $offset = ((int) ($m[7] ?? 0)) * 60 + (int) ($m[8] ?? 0);
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59 || (int) ($m[8] ?? 0) > 59 || $offset > 14 * 60) return null;
        try {
            $at = Carbon::parse($raw);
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
            'macro_output_id' => $id, 'page_id' => $page, 'page_name' => mb_substr((string) $row->PAGE, 0, 255), 'value' => $value, 'event_time' => $at,
            'created_at' => now(), 'updated_at' => now(),
        ] + ($value === null
            ? ['state' => self::WAITING, 'error_code' => 'no_value', 'next_at' => $at + self::VALUE_CHECKS[0]]
            : ['state' => self::QUEUED, 'error_code' => null, 'next_at' => self::now() + self::LOST_SECONDS]));
        if ($made === 1 && $value !== null) self::dispatch($id);
    }

    /**
     * Isang subok ng job. Ang hindi inaasahang error ay iniuulat; ang row ay gagalawin ulit ng sweep ayon sa next_at (ang queued
     * ay may bagong job; ang sending ay failed:unconfirmed). Walang tawag sa loob ng bukas na transaction: ang rollback nito ay
     * mag-aalis ng naka-save na "sending".
     */
    public function run(int $rowId): void
    {
        try {
            if (DB::transactionLevel() === 0 && self::ready()) $this->attempt($rowId);
        } catch (Throwable $e) {
            self::fault('send', $e);
        }
    }

    private function attempt(int $id): void
    {
        $s = DB::table(self::TABLE)->where('macro_output_id', $id)->first();
        if (!$s) return;
        // May tumakbong job ng order: hindi na nakabinbin ang dagdag na job nito.
        if ($s->again_at !== null) DB::table(self::TABLE)->where('macro_output_id', $id)->update(['again_at' => null]);
        if ($s->state !== self::QUEUED) return;
        $order = MacroOutput::query()->whereKey($id)->first(['id', 'PAGE', 'botcake_psid', 'COD', 'created_at']);
        $page = (string) $order?->PAGE;
        $ref = self::ref($id);
        // Ang created_at ay isinulat mula sa parehong oras ng app na pinagmulan ng event_time (segundo lang ang parehong
        // naka-save). Ang id na nagamit ulit pagkatapos maalis ang laman ng macro_output ay ibang order: hindi ito tatawagan.
        // Ang created_at at ang PSID ay galing sa iisang basa.
        $refused = match (true) {
            !$order => 'order_gone',
            $order->created_at?->getTimestamp() !== (int) $s->event_time => 'order_changed',
            default => null,
        };
        if ($refused === null && (!self::live((int) $s->event_time) || !$this->on($page))) {
            $this->move($s, self::OFF);

            return;
        }
        $refused ??= match (true) {
            self::tooOld($s) => 'too_old',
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
        // Ang PSID ay sa page na ito lang, at ang address ang pumipili ng Meta app. Unang 8: ang order_ref at page id; huling 8:
        // ang address. Ang order na puro tanggi na may kilalang code pa lang ang sagot ay ang unang 8 lang ang hawak, kaya
        // puwede itong sumunod sa naitamang address.
        $current = $this->pageId($page);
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
            // Isa lang ang nakakapag-save ng halaga; ang nahuli ay humihinto (ang nauna ang tatawag gamit ang sa kanya).
            if (!$this->move($s, self::QUEUED, ['value' => $value, 'error_code' => null], true)) return;
            $s->value = $value;
        }

        $this->call($s, $order, $to, $target, (string) $ref);
    }

    private static function tooOld(object $s): bool
    {
        return self::now() - (int) $s->event_time > self::MAX_AGE;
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
                $gate = $this->gate($s, $locks);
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
            if (self::tooOld($s)) {
                $this->move($s, self::FAILED, ['error_code' => 'too_old']);

                return;
            }
            // Naka-save muna na nagsimula ang tawag, kasama ang halagang ipapadala. Hindi natuloy ang sulat = walang tawag.
            $try = (int) $s->attempts + 1;
            if (!$this->move($s, self::SENDING, ['attempts' => $try, 'target' => $target, 'next_at' => self::now() + self::STALE_SECONDS])) return;
            $locked = strlen((string) $s->target) === 16;
            $s->state = self::SENDING;
            $s->attempts = $try;

            $answer = $this->post($to, (string) $s->page_id, [
                'psid' => (string) $order->botcake_psid, 'value' => (string) $s->value, 'currency' => 'PHP',
                'event_time' => (int) $s->event_time, 'order_ref' => $ref,
            ]);
            $this->record($s, $answer, $target, $locked, $gate === 'trial');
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
     * Ang puwesto (hindi naghihintay) at ang pause ng page. Pagkatapos ng pause, ang order lang na pinili ng sweep (trial_at) ang
     * sinusubukan; ang iba ay naghihintay. Ang piniling walang puwesto ay nananatiling subok ng page. Binabasa ulit ang pause sa
     * ilalim ng lock ng page, at inilalagay ang susunod na 30 minuto bago ang tawag. Kaya isang tawag lang kada page kada 30
     * minuto, anuman ang sagot (pati hindi tiyak), hanggang may tagumpay na mag-alis ng pause.
     * @param array<int, \Illuminate\Contracts\Cache\Lock> $locks ang mga nakuhang lock
     * @return string go | trial | PAUSED | WAITING (walang puwesto)
     */
    private function gate(object $s, array &$locks): string
    {
        $key = self::pauseKey((string) $s->page_id);
        $waits = fn (mixed $until): bool => $until !== null && ((int) $until > self::now() || $s->trial_at === null);
        if ($waits(Cache::get($key))) return self::PAUSED;
        $place = null;
        for ($i = 1; $i <= self::PLACES && $place === null; $i++) {
            $lock = Cache::lock(self::placeKey($i), self::PLACE_SECONDS);
            if ($lock->get()) $place = $locks[] = $lock;
        }
        if ($place === null) return self::WAITING;
        $until = Cache::get($key);
        if ($waits($until)) return self::PAUSED;
        if ($until === null) return 'go';

        $trial = Cache::lock('purchase-events:trial:' . $s->page_id, self::PLACE_SECONDS);
        if (!$trial->get()) return self::WAITING;
        $locks[] = $trial;
        $until = Cache::get($key);
        if ($waits($until)) return self::PAUSED;
        if ($until === null) return 'go';
        Cache::put($key, self::now() + self::PAUSE_SECONDS, self::PAGE_STATE_SECONDS);

        return 'trial';
    }

    /**
     * Ang isang tawag. Walang ulit saanman: walang redirect, walang retry ng Laravel, walang kusang ulit ng Guzzle (kapag
     * walang error at walang sagot, o cURL error 65: _curl_retries), at sariling bagong koneksyon (umuulit ang cURL ng POST kapag
     * nagsara ang muling ginamit na koneksyon). Ang katawan ay binabasa hanggang 64 KB lang: ang write function ay tumatanggi sa
     * susunod na piraso, kaya pinuputol ng cURL ang download. Ang stream option ng Guzzle ay hindi ginagamit: ibang handler iyon,
     * na walang kabuuang 60 s.
     * @return array{status: ?int, body: string, too_large: bool} status null = walang sagot
     */
    private function post(array $to, string $pageId, array $body): array
    {
        $text = '';
        $tooLarge = false;
        $write = static function ($curl, string $piece) use (&$text, &$tooLarge): int {
            if ($tooLarge || strlen($text) + strlen($piece) > self::MAX_BODY) {
                $tooLarge = true;

                return 0;
            }
            $text .= $piece;

            return strlen($piece);
        };
        try {
            $res = Http::withToken($to['key'])->acceptJson()->asJson()->withOptions(Gateways::httpOptions())->withoutRedirecting()
                ->withOptions(['_curl_retries' => 2, 'expect' => false, 'version' => '1.1', 'curl' => [
                    CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true, CURLOPT_WRITEFUNCTION => $write,
                ]])
                ->connectTimeout(self::CONNECT_SECONDS)->timeout(self::CALL_SECONDS)
                ->post(GatewayProvider::pageEndpoint($to['url'], $pageId, 'purchase-events'), $body);
            // Sa tunay na tawag, ang katawan ay nasa $text at blangko ang sa response; sa fake ng Laravel, baligtad.
            if ($text === '') $text = $res->body();

            return ['status' => $res->status(), 'body' => $text, 'too_large' => $tooLarge || strlen($text) > self::MAX_BODY];
        } catch (Throwable) {
            return ['status' => null, 'body' => '', 'too_large' => $tooLarge]; // ang mensahe ay maaaring may laman ng tawag: hindi iniuulat
        }
    }

    /**
     * Ang resulta, kapag ang subok na ito pa ang hawak ng row (hindi bumababa ang attempts). Ang "sent" lang ang nakakapagpalit
     * din ng failed:unconfirmed, at ng parehong subok lang: wala nang ibang subok na puwedeng magsimula. Ang nahuling sagot ay
     * walang epekto sa pause.
     */
    private function record(object $s, array $answer, string $target, bool $locked, bool $trial): void
    {
        $a = self::read($answer);
        $values = ['http_status' => $answer['status'], 'error_code' => $a['code'], 'meta_code' => $a['meta_code'], 'meta_subcode' => $a['meta_subcode']];
        if ($a['result'] === self::SENT) {
            $sent = DB::table(self::TABLE)->where('macro_output_id', $s->macro_output_id)->whereIn('state', [self::SENDING, self::UNCONFIRMED])
                ->where('attempts', $s->attempts)->update(['state' => self::SENT, 'next_at' => null, 'failed_at' => null, 'sent_at' => now(), 'updated_at' => now()] + $values) === 1;
            if ($sent) $this->pageWorks((string) $s->page_id);

            return;
        }
        if (in_array($a['result'], [self::HELD, self::HELD_HERE], true)) {
            // Ang kilalang code lang ang nagpapalaya ng address, at kung wala pang sagot na nag-lock nito nang buo.
            $moved = $this->move($s, self::WAITING, ['target' => $a['result'] === self::HELD && !$locked ? substr($target, 0, 8) : $target,
                'failed_at' => self::now(), 'next_at' => self::now() + self::PAUSE_SECONDS] + $values);
        } else {
            $moved = $this->move($s, $a['result'], $values);
        }
        if ($moved && in_array($a['result'], [self::HELD, self::HELD_HERE, self::SETUP], true)) $this->setupFailed((string) $s->page_id, (string) $a['code'], $trial);
    }

    /**
     * Ang sagot ng gateway (071), na hindi pinagkakatiwalaan: ang HTTP status, error.code, status, meta_code at meta_subcode lang,
     * sinuri ang uri at haba. Ang hindi napatunayan ay failed:unconfirmed.
     * - 429: karaniwang sagot ng Laravel (walang sariling code ng 071), kaya hindi ito makikilala sa sagot ng isang proxy.
     * - 502 na may code ng Meta: ang problema sa setup lang ang kinikilala. Ang rate limit at ang iba ay hindi tiyak: kapag may
     *   error, inaalis ng 071 (PurchaseEvents::refused) ang HTTP status at ang events_received ng Meta, at null ang isinasagot.
     * @return array{result: string, code: ?string, meta_code: ?int, meta_subcode: ?int} result: isang estado, HELD o HELD_HERE
     */
    private static function read(array $answer): array
    {
        $out = fn (string $result, ?string $code, ?int $meta = null, ?int $sub = null) => ['result' => $result, 'code' => $code, 'meta_code' => $meta, 'meta_subcode' => $sub];
        $http = $answer['status'];
        if ($answer['too_large']) return $out(self::UNCONFIRMED, $http !== null && $http >= 200 && $http < 300 ? 'not_confirmed' : 'too_large');
        if ($http === null) return $out(self::UNCONFIRMED, 'no_answer');

        $json = json_decode($answer['body'], true);
        $json = is_array($json) ? $json : [];
        $code = is_array($json['error'] ?? null) ? ($json['error']['code'] ?? null) : null;
        $code = in_array($code, self::CODES, true) ? $code : null;

        if ($http === 200 && ($json['status'] ?? null) === 'sent') return $out(self::SENT, null);
        if ($code !== null && (self::REFUSALS[$code] ?? null) === $http) return $out(self::HELD, $code);
        if ($http === 404) return $out(self::HELD_HERE, 'http_404');
        if ($http === 401 || $http === 403) return $out(self::SETUP, 'http_' . $http);
        if ($http === 422) return $out(self::FAILED, in_array($code, ['page_not_connected', 'page_not_sendable'], true) ? $code : 'http_422');
        if ($http === 502 && self::metaRefused($json)) {
            [$meta, $sub] = [$json['meta_code'], $json['meta_subcode']];
            if (in_array($meta, self::META_TOKEN, true)) return $out(self::SETUP, 'meta_token', $meta, $sub);
            if (in_array($meta, self::META_PERMISSION, true) || ($meta >= 200 && $meta <= 299)) return $out(self::SETUP, 'meta_permission', $meta, $sub);

            return $out(self::UNCONFIRMED, 'http_502', $meta, $sub);
        }

        return $out(self::UNCONFIRMED, match (true) {
            $http >= 200 && $http < 300 => 'not_confirmed',
            $http >= 300 && $http < 400 => 'redirect',
            $http === 409 && $code === 'in_progress' => 'in_progress',
            default => 'http_' . $http,
        });
    }

    /** Ang eksaktong hugis ng 502 ng 071 na may numerong code ng Meta, at walang natanggap na event. */
    private static function metaRefused(array $json): bool
    {
        $number = fn (mixed $v): bool => is_int($v) && $v >= 0 && $v <= 2147483647;
        $text = fn (mixed $v): bool => $v === null || is_string($v);

        return count($json) === count(self::FAILED_KEYS) && array_diff(self::FAILED_KEYS, array_keys($json)) === []
            && $json['status'] === 'failed' && in_array($json['events_received'], [null, 0], true) && $number($json['meta_code'])
            && ($json['meta_subcode'] === null || $number($json['meta_subcode'])) && $text($json['meta_message']) && $text($json['fbtrace_id']);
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
     * Kada minuto, isa-isa (lock). Ang sending na lampas na sa oras ay failed:unconfirmed, kahit nakapatay ang site: hindi ito
     * kailanman bumabalik sa queue. Kapag nakapatay ang site, ang mga naghihintay ay skipped:off. Kung hindi, hanggang 200 job:
     * hanggang 100 mula sa mga naka-pause (release), saka ang mga oras na (laging 50 man lang), saka hanggang 50 na dagdag na job
     * ng mga nawalan ng job (againRoom). Ang lampas na sa 6 na araw ay pangwakas, walang job.
     * @return array{queued: int, freed: int, failed: int, off: int}
     */
    public function sweep(): array
    {
        $out = ['queued' => 0, 'freed' => 0, 'failed' => 0, 'off' => 0];
        if (!self::ready()) return $out;
        $lock = Cache::lock('purchase-events:sweep', 300);
        if (!$lock->get()) return $out;
        try {
            return $this->sweepNow($out);
        } finally {
            $lock->release();
        }
    }

    private function sweepNow(array $out): array
    {
        $now = self::now();
        foreach ($this->due(self::SENDING, $now, self::SWEEP_LIMIT) as $s) $out['failed'] += (int) $this->move($s, self::UNCONFIRMED, ['error_code' => 'no_result']);
        if (self::since() === null) {
            $open = DB::table(self::TABLE)->whereIn('state', [self::WAITING, self::PAUSED, self::QUEUED])->limit(self::SWEEP_LIMIT)->pluck('macro_output_id');
            $out['off'] = $this->stop($open->all(), [self::WAITING, self::PAUSED, self::QUEUED]);

            return $out;
        }
        foreach ($this->due(self::PAUSED, $now, self::SWEEP_LIMIT) as $s) $out['failed'] += (int) $this->move($s, self::FAILED, ['error_code' => 'too_old']);
        $this->stopOffNames($out);
        $this->fromPause($now, $out);
        foreach ($this->due(self::WAITING, $now, self::SWEEP_LIMIT - self::AGAIN_LIMIT - $out['queued']) as $s) {
            if (self::tooOld($s)) $out['failed'] += (int) $this->move($s, self::FAILED, ['error_code' => 'too_old']);
            else $out['queued'] += (int) $this->requeue($s);
        }
        $room = self::AGAIN_LIMIT - DB::table(self::TABLE)->where('again_at', '>', $now - self::AGAIN_SECONDS)->count();
        foreach ($this->due(self::QUEUED, $now, self::AGAIN_LIMIT) as $s) {
            if (self::tooOld($s)) {
                $out['failed'] += (int) $this->move($s, self::FAILED, ['error_code' => 'too_old']);
            } elseif ($room > 0 && $this->requeue($s, ['again_at' => $now, 'next_at' => $now + self::AGAIN_SECONDS])) {
                $room--;
                $out['queued']++;
            }
        }

        return $out;
    }

    /**
     * Ang mga naka-pause, hanggang kalahati ng takbo. Ang mga page na tapos na ang pause: isang order bawat isa, ang pinakamatagal
     * nang naghihintay ng subok muna, hanggang 10 ang nakabinbin sa buong site (trial_at, hanggang tumakbo ang tawag). Ang mga page na wala
     * nang pause: hati-hati, ang may pinakalumang order muna. Isang query ng page, isa ng mga subok, at isang basa ng cache.
     */
    private function fromPause(int $now, array &$out): void
    {
        // Ang mga subok na walang nakuhang puwesto ang mauuna, ang pinakamatagal muna, at walang bagong pipiliin hanggang tumakbo
        // ang mga ito: kung hindi, laging nauunahan ng bago ang luma kapag mas marami ang worker kaysa sa dalawang puwesto.
        $trials = DB::table(self::TABLE)->whereNotNull('trial_at')->orderBy('trial_at')->orderBy('page_id')->limit(self::GROUPS)->get();
        $blocked = $trials->where('state', self::WAITING);
        foreach ($blocked as $s) if ((int) $s->next_at <= $now) $out['queued'] += (int) $this->requeue($s);
        $trying = $trials->pluck('page_id')->flip();

        $pages = DB::table(self::TABLE)->where('state', self::PAUSED)->groupBy('state', 'page_id')->selectRaw('page_id, MIN(macro_output_id) AS first_id')
            ->orderBy('first_id')->limit(self::GROUPS)->get();
        if ($pages->isEmpty()) return;
        $until = Cache::many($pages->map(fn ($p) => self::pauseKey($p->page_id))->all());
        $until = fn (object $p) => $until[self::pauseKey($p->page_id)] ?? null;

        $ended = $pages->filter(fn ($p) => $until($p) !== null && (int) $until($p) <= $now && !isset($trying[$p->page_id]))
            ->sort(fn ($a, $b) => [(int) $until($a), $a->first_id] <=> [(int) $until($b), $b->first_id]);
        foreach ($ended->take($blocked->isEmpty() ? max(0, self::TRIALS - count($trying)) : 0) as $p) {
            foreach ($this->oldest($p->page_id, 1) as $s) $out['queued'] += (int) $this->requeue($s, ['trial_at' => $now]);
        }

        $left = intdiv(self::SWEEP_LIMIT, 2) - $out['queued'];
        $open = $pages->filter(fn ($p) => $until($p) === null)->values();
        foreach ($open as $i => $p) {
            if ($left < 1) break;
            foreach ($this->oldest($p->page_id, max(1, intdiv($left, count($open) - $i))) as $s) {
                $n = (int) $this->requeue($s);
                $left -= $n;
                $out['queued'] += $n;
            }
        }
    }

    private function oldest(string $pageId, int $limit): \Illuminate\Support\Collection
    {
        return DB::table(self::TABLE)->where('state', self::PAUSED)->where('page_id', $pageId)->orderBy('macro_output_id')->limit($limit)->get();
    }

    /**
     * Ang pangalan ng page na pinatay habang may naghihintay: skipped:off na ang mga order na iyon lang ang PAGE, kahit buksan ulit
     * bago ang susunod na subok (dalawang pangalan ay puwedeng iisa ang page id). Hanggang 200 ang binabasa sa isang takbo, at
     * ang PAGE ng order mismo ang sinusuri: ang nailipat na sa ibang pangalan ay itinatama, at ang walang order ay pangwakas, kaya
     * hindi nila nahaharangan ang iba.
     */
    private function stopOffNames(array &$out): void
    {
        $left = self::SWEEP_LIMIT;
        foreach ([self::WAITING, self::PAUSED] as $state) {
            $names = DB::table(self::TABLE)->where('state', $state)->groupBy('state', 'page_name')->select('page_name')->limit(self::GROUPS)->pluck('page_name');
            foreach ($names as $name) {
                if ($left < 1) return;
                if ($this->on((string) $name)) continue;
                $ids = DB::table(self::TABLE)->where('state', $state)->where('page_name', $name)->orderBy('macro_output_id')->limit($left)->pluck('macro_output_id')->all();
                $left -= count($ids);
                $now = MacroOutput::query()->whereKey($ids)->pluck('PAGE', 'id');
                $gone = array_values(array_diff($ids, $now->keys()->all()));
                if ($gone) {
                    $out['failed'] += DB::table(self::TABLE)->whereIn('macro_output_id', $gone)->where('state', $state)
                        ->update(['state' => self::FAILED, 'error_code' => 'order_gone', 'next_at' => null, 'trial_at' => null, 'failed_at' => self::now(), 'updated_at' => now()]);
                }
                foreach ($now->mapToGroups(fn ($page, $id) => [(string) $page => $id]) as $page => $of) {
                    if (!$this->on((string) $page)) $out['off'] += $this->stop($of->all(), [$state]);
                    else DB::table(self::TABLE)->whereIn('macro_output_id', $of->all())->update(['page_name' => mb_substr((string) $page, 0, 255)]);
                }
            }
        }
    }

    private function due(string $state, int $now, int $limit): \Illuminate\Support\Collection
    {
        return DB::table(self::TABLE)->where('state', $state)->where('next_at', '<=', $now)->orderBy('next_at')->limit($limit)->get();
    }

    /**
     * Ang sending ay hindi kailanman kasama: maaaring umabot na ito sa Meta.
     * @param array<int, int> $ids
     * @param array<int, string> $states
     * @return int ilan ang naging skipped:off
     */
    private function stop(array $ids, array $states): int
    {
        if (!$ids) return 0;

        return DB::table(self::TABLE)->whereIn('macro_output_id', $ids)->whereIn('state', $states)
            ->update(['state' => self::OFF, 'next_at' => null, 'trial_at' => null, 'failed_at' => null, 'updated_at' => now()]);
    }

    /** Bagong job kung hindi pa nagalaw ang row: ang next_at ay kasama sa bantay, kaya isang sweep lang ang nananalo. */
    private function requeue(object $s, array $values = []): bool
    {
        if (!$this->move($s, self::QUEUED, $values + ['next_at' => self::now() + self::LOST_SECONDS])) return false;
        self::dispatch((int) $s->macro_output_id);

        return true;
    }

    /**
     * Ang palit ng estado, kapag ang row ay gaya pa rin ng nabasa: ang estado at ang bilang ng tawag, at ang next_at maliban sa
     * sending. Papuntang sending: pati ang halagang ipapadala. $first: kapag wala pang halaga lang. Ang tapos na estado ay
     * walang next_at, at ang subok ng page (trial_at) ay nananatili lang habang naka-queue o naghihintay.
     */
    private function move(object $s, string $to, array $values = [], bool $first = false): bool
    {
        if (!in_array($to, self::OPEN, true)) $values += ['next_at' => null, 'failed_at' => in_array($to, self::PROBLEMS, true) ? self::now() : null];
        if (!in_array($to, [self::QUEUED, self::WAITING], true)) $values += ['trial_at' => null];
        $q = DB::table(self::TABLE)->where('macro_output_id', $s->macro_output_id)->where('state', $s->state)->where('attempts', $s->attempts);
        // Ang tawag ay kilala sa bilang nito; ang next_at ng nabasang row ay mula bago ang tawag.
        if ($s->state !== self::SENDING) $q->where('next_at', $s->next_at);
        if ($to === self::SENDING) $q->where('value', $s->value);
        if ($first) $q->whereNull('value');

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
            'http_422' => 'The gateway refused the data (HTTP 422)',
            'page_kept' => 'This page connection is kept, not used, on the gateway',
            'page_not_found' => 'The gateway does not know this page',
            'unknown_host' => 'The gateway address has no Meta app',
            'app_not_connected' => 'The page is not connected to the Meta app of its address',
            'page_not_connected' => 'The page is not connected on the gateway',
            'page_not_sendable' => 'The page key can only receive on the gateway',
            'no_gateway' => 'The page has no gateway address or no key of its own',
            'target_changed' => 'The page id, address or site changed, so it was not sent again',
            'too_old' => 'Not sent within 6 days',
            'no_answer' => 'Not confirmed: the gateway did not answer',
            'not_confirmed' => 'Not confirmed: the gateway did not say it was sent',
            'no_result' => 'Not confirmed: the call was interrupted',
            'redirect' => 'Not confirmed: the gateway address redirects',
            'in_progress' => 'Not confirmed: the gateway was still sending it',
            'too_large' => 'Not confirmed: the answer was too large',
            'no_site' => 'The site name is not set',
            'bad_psid' => 'The order has no valid customer id',
            'order_gone' => 'The order row is gone',
            'order_changed' => 'The order row is not the one the event was made for',
            default => preg_match('/\Ahttp_([0-9]{3})\z/', $code, $m) ? 'Not confirmed: the gateway answered HTTP ' . $m[1] : 'Other',
        };
    }

    /** Ang mga failure mula $from, kada page at dahilan, pinakabago muna (failed_at: kailan pumalya, hindi kailan ginawa ang order). */
    private static function failures(int $from, int $limit): \Illuminate\Support\Collection
    {
        return DB::table(self::TABLE)->where('failed_at', '>=', $from)->groupBy('page_id', 'error_code')
            ->selectRaw('page_id, error_code, COUNT(*) AS n, MAX(failed_at) AS last_at')->orderByDesc('last_at')->limit($limit)->get();
    }

    /**
     * Ang alert ng mga page na naka-pause at may tanda ngayong araw ng Manila, para sa banner ng mga problema (ProblemsPanel):
     * ang unang 3 page (ayon sa oras ng tanda), at isang linya para sa natitira. Isang query, isang basa ng mga pangalan at
     * dalawang basa ng cache, gaano man karami ang page (hanggang 1,000). Ang since ay ang una sa araw, kaya ang Done ay hanggang
     * sa susunod na araw. Hindi nagpapabagsak ng banner.
     * @return array<int, array{page: string, text: string, since: string}>
     */
    public static function alerts(): array
    {
        try {
            if (self::since() === null || !self::ready()) return [];
            $orders = [];
            $failures = self::failures(now('Asia/Manila')->startOfDay()->getTimestamp(), self::GROUPS);
            foreach ($failures as $f) {
                if (in_array($f->error_code, self::SETUP_CODES, true)) $orders[$f->page_id] = ($orders[$f->page_id] ?? 0) + (int) $f->n;
            }
            if (!$orders) return [];
            $names = BotcakeChat::pageMap();
            $ids = array_map('strval', array_keys($orders));
            $marks = Cache::many(array_map(self::alertKey(...), $ids));
            $until = Cache::many(array_map(self::pauseKey(...), $ids));
            $shown = [];
            foreach ($ids as $id) {
                $mark = $marks[self::alertKey($id)] ?? null;
                if (is_array($mark) && isset($names[$id]) && ($until[self::pauseKey($id)] ?? null) !== null) $shown[] = ['id' => $id] + $mark;
            }
            usort($shown, fn ($a, $b) => [(int) $a['at'], $a['id']] <=> [(int) $b['at'], $b['id']]);
            $line = fn (string $page, int $at, string $text) => ['page' => $page, 'text' => 'Purchase events paused (replies are not affected): ' . $text,
                'since' => Carbon::createFromTimestamp($at, 'Asia/Manila')->format('Y-m-d H:i:s')];
            $out = [];
            foreach (array_slice($shown, 0, self::BANNER_PAGES) as $p) $out[] = $line((string) $names[$p['id']], (int) $p['at'], self::cause((string) $p['cause']) . '. Orders: ' . $orders[$p['id']]);
            $more = count($shown) - self::BANNER_PAGES;
            if ($more > 0) {
                $out[] = $line(ProblemsPanel::SITE, (int) $shown[self::BANNER_PAGES]['at'], 'and ' . (count($failures) < self::GROUPS ? '' : 'at least ') . $more . ' more ' . ($more === 1 ? 'page' : 'pages'));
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
     * Ang unconfirmed: ilan, at kung kailan ang huli.
     * @return array{since: ?string, pages_on: int, unconfirmed: ?array{today: int, week: int, last: string}, counts: array<string, array{today: int, week: int}>, oldest_wait: ?int, problems: array<int, array{page: string, cause: string, count: int, last: string}>}
     */
    public static function panel(): array
    {
        $numbers = Cache::remember('purchase-events:panel:v2', 60, function () {
            $today = now('Asia/Manila')->startOfDay();
            $from = $today->copy()->subDays(6)->getTimestamp();
            $rows = DB::table(self::TABLE)->whereIn('state', self::STATES)->where('event_time', '>=', $from)->groupBy('state')
                ->selectRaw('state, COUNT(*) AS week, SUM(CASE WHEN event_time >= ? THEN 1 ELSE 0 END) AS today, MIN(event_time) AS oldest, MAX(failed_at) AS last_failed', [$today->getTimestamp()])->get()->keyBy('state');
            $counts = [];
            foreach (self::STATES as $s) if (isset($rows[$s])) $counts[$s] = ['today' => (int) $rows[$s]->today, 'week' => (int) $rows[$s]->week];
            $problems = self::failures($from, 50);
            $setting = fn (string $provider, string $key) => PageSetting::where('provider', $provider)->where('key', $key)->where('active', true)
                ->orderBy('id')->limit(2000)->get(['page_name', 'value', 'is_secret']);
            $names = [];
            foreach ($problems->isEmpty() ? [] : $setting('botcake', 'page_id') as $p) $names[trim((string) $p->plainValue())] = (string) $p->page_name;

            return [
                'pages_on' => $setting(self::PROVIDER, self::KEY)->filter(fn ($p) => strtolower(trim((string) $p->plainValue())) === 'on')->count(),
                'unconfirmed' => isset($counts[self::UNCONFIRMED]) ? $counts[self::UNCONFIRMED] + ['last' => Carbon::createFromTimestamp((int) $rows[self::UNCONFIRMED]->last_failed, 'Asia/Manila')->format('Y-m-d H:i')] : null,
                'counts' => $counts, 'oldest' => $rows->only(self::OPEN)->min('oldest'),
                'problems' => $problems->map(fn ($p) => ['page' => $names[$p->page_id] ?? 'Unknown page', 'cause' => self::cause((string) $p->error_code), 'count' => (int) $p->n,
                    'last' => Carbon::createFromTimestamp((int) $p->last_at, 'Asia/Manila')->format('Y-m-d H:i')])->all(),
            ];
        });

        return ['since' => self::since()?->setTimezone('Asia/Manila')->format('Y-m-d H:i'), 'pages_on' => $numbers['pages_on'], 'unconfirmed' => $numbers['unconfirmed'], 'counts' => $numbers['counts'],
            'oldest_wait' => $numbers['oldest'] === null ? null : max(0, self::now() - (int) $numbers['oldest']), 'problems' => $numbers['problems']];
    }
}
