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
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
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
 * - ang eksaktong sagot ng Laravel ng gateway na walang ganitong route (noRoute), sa eksaktong parehong address lang. Ang ibang
 *   404 ay failed:unconfirmed (amendment 4).
 * Ang tseke ng doble ng gateway ay dagdag lang: hindi ito inaasahan dito.
 *
 * Amendment 4: ang sagot na hindi tiyak na maaaring problema ng buong address ay humahawak sa address (holdKey) nang 60 s, saka
 * 2 at 5 minuto. Pagkatapos ng bawat hawak, isang order lang ang sumusubok. Hiwalay ito sa pause ng page.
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
    private const NO_ROUTE = 'no_route';
    /** Ang mga resulta ng sagot na hindi estado: hawak, at kung malaya ang address pagkatapos. */
    private const HELD = 'held';
    private const HELD_HERE = 'held_here';
    /** Ang eksaktong mga key ng 502 ng 071 (PurchaseEvent::toApi). */
    private const FAILED_KEYS = ['status', 'events_received', 'meta_code', 'meta_subcode', 'meta_message', 'fbtrace_id'];
    /** Ang mga error_code na problema sa setup ng page (para sa alert). */
    private const SETUP_CODES = ['meta_permission', 'meta_token', 'unauthorized', 'page_kept', 'page_not_found', 'unknown_host', 'app_not_connected',
        'http_401', 'http_403', 'http_404', self::NO_ROUTE];
    /** Ang mga code ng gateway na itinatabi; ang iba ay "http_<status>", kaya walang text ng sagot sa table. */
    private const CODES = ['unauthorized', 'page_kept', 'page_not_found', 'unknown_host', 'app_not_connected', 'page_not_connected', 'page_not_sendable', 'in_progress'];
    private const MAX_BODY = 65536;

    /** Ang hawak ng address: segundo, ayon sa step. Ang epekto ng sagot sa hawak: BAD = simula o mas matagal, GOOD = tapos. */
    public const HOLD_STEPS = [60, 120, 300];
    private const BAD = 'bad';
    private const GOOD = 'good';
    private const HOLDS_KEY = 'purchase-events:holds';
    /** Ang pinakamaraming address sa bilang ng panel (ang hawak mismo ay walang ganitong hangganan). */
    private const HOLDS = 50;
    /** Ang mga order na naharang ng address ay ginigising nang tig-isa kada 2 s (30 kada minuto kada address). */
    private const HOLD_GAP = 2;

    /**
     * Ang subok ng page na walang nakuhang puwesto: sa kanya ang huling puwesto (ang iba ay sa una lang) hanggang makakuha siya.
     * Nag-e-expire ito, at inaalis ng sweep kapag hindi na subok ang order.
     */
    public const TURN_KEY = 'purchase-events:turn';
    public const TURN_SECONDS = 600;

    /** Ang oras ng isang takbo ng sweep (mas maikli sa lock nito), at ilang pangalan ang sabay na binabasa ang settings. */
    public const SWEEP_SECONDS = 50;
    private const SWEEP_LOCK_SECONDS = 300;
    private const NAMES = 200;

    /**
     * Ang hintay (ms) bago ang ikalawa at ikatlong subok ng INSERT, ang kabuuang oras na puwedeng lumipas bago ang isa pang subok,
     * at ang lock wait ng bawat INSERT (segundo; 1 ang pinakamaikli ng MySQL, 50 ang default). Pinakamatagal: mga 3.2 s.
     */
    private const INSERT_WAITS = [50, 100];
    public const INSERT_LIMIT_MS = 2500;
    private const INSERT_LOCK_SECONDS = 1;
    /** Ang mga error ng MySQL na inuulit: lock wait timeout at deadlock. */
    private const INSERT_AGAIN = [1205, 1213];

    private const READY_KEY = 'purchase-events:ready';

    /** Kailan titigil ang takbo ng sweep (hrtime, ns): ang tunay na oras. */
    private float $until = INF;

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

    /** Hanggang kailan (Unix) hindi pipiliin ang page para sa subok, dahil hawak ang address nito. Hindi ito ang pause ng page. */
    private static function laterKey(string $pageId): string
    {
        return 'purchase-events:later:' . $pageId;
    }

    /**
     * Ang hawak ng buong address: {id, step, until}. Ang lumipas na until ay nananatili: isang order muna ang susubukan. Ang id ay
     * nagbabago sa bawat subok, kaya ang subok na iyon lang ang nakakapagpalit ng hawak.
     */
    public static function holdKey(string $url): string
    {
        return 'purchase-events:hold:' . hash('sha256', $url);
    }

    private static function slotKey(string $url): string
    {
        return 'purchase-events:slot:' . hash('sha256', $url);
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

        // Ang created_at ng order mismo, gaya ng basa at sulat ng iisang session (attempt). Karaniwang SELECT: ang INSERT … SELECT
        // ay nagla-lock ng row ng order, at maghihintay sa ibang sumusulat nito. Ang oras ng INSERT ay ang unang updated_at.
        $created = DB::table('macro_output')->where('id', $id)->value('created_at');
        if ($created === null) return;
        $value = self::amount((string) $row->COD);
        $made = self::insert([
            'macro_output_id' => $id, 'page_id' => $page, 'page_name' => mb_substr((string) $row->PAGE, 0, 255), 'value' => $value, 'event_time' => $at,
            'created_at' => $created, 'updated_at' => now(),
        ] + ($value === null
            ? ['state' => self::WAITING, 'error_code' => 'no_value', 'next_at' => $at + self::VALUE_CHECKS[0]]
            : ['state' => self::QUEUED, 'error_code' => null, 'next_at' => self::now() + self::LOST_SECONDS]));
        if ($made === 1 && $value !== null) self::dispatch($id);
    }

    /**
     * Ang INSERT lang ang inuulit (hanggang 3), pagkatapos ng commit ng order, at sa deadlock o lock timeout lang. Ang tumatawag ay
     * maaaring may lock ng customer, kaya maikli ang lock wait ng bawat subok (lockWait), at walang bagong subok kapag lumampas na sa
     * hangganan ang lumipas na oras. Ang deadlock sa loob ng transaction ay rollback ng buong transaction: walang ulit doon.
     */
    private static function insert(array $row): int
    {
        $start = hrtime(true);
        $old = self::lockWait();
        try {
            for ($try = 0; ; $try++) {
                try {
                    return DB::table(self::TABLE)->insertOrIgnore($row);
                } catch (QueryException $e) {
                    $wait = self::INSERT_WAITS[$try] ?? null;
                    if ($wait === null || DB::transactionLevel() > 0 || !in_array((int) ($e->errorInfo[1] ?? 0), self::INSERT_AGAIN, true)
                        || intdiv(hrtime(true) - $start, 1000000) + $wait > self::INSERT_LIMIT_MS) throw $e;
                    Sleep::for($wait)->milliseconds();
                }
            }
        } finally {
            if ($old !== null) self::lockWaitBack($old);
        }
    }

    /**
     * Ang maikling lock wait ng session para sa INSERT ng event lang (MySQL at MariaDB, labas ng transaction).
     * @return ?int ang dating halaga, o null kapag walang binago
     */
    private static function lockWait(): ?int
    {
        if (DB::transactionLevel() > 0 || !in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) return null;
        $old = (int) DB::scalar('select @@session.innodb_lock_wait_timeout');
        if ($old <= self::INSERT_LOCK_SECONDS) return null;
        DB::statement('set session innodb_lock_wait_timeout = ' . self::INSERT_LOCK_SECONDS);

        return $old;
    }

    /** Ibinabalik ang dating halaga. Kung hindi, isinasara ang koneksyon: ang susunod na query ay may bagong session. */
    private static function lockWaitBack(int $old): void
    {
        try {
            DB::statement('set session innodb_lock_wait_timeout = ' . $old);
        } catch (Throwable $e) {
            DB::disconnect();
            self::fault('lock wait', $e);
        }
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
        $wrap = DB::getQueryGrammar()->wrap(...);
        $order = MacroOutput::query()->join(self::TABLE, self::TABLE . '.macro_output_id', '=', 'macro_output.id')->where('macro_output.id', $id)
            ->select(['macro_output.id', 'macro_output.PAGE', 'macro_output.botcake_psid', 'macro_output.COD'])
            ->selectRaw($wrap('macro_output.created_at') . ' = ' . $wrap(self::TABLE . '.created_at') . ' AS same_time')->first();
        $page = (string) $order?->PAGE;
        $ref = self::ref($id);
        // Ang created_at ng order at ang kopya nito sa event ay inihahambing ng database sa iisang query, kaya sa iisang session:
        // walang epekto ang time zone nito (parehong TIMESTAMP, ayon sa ready). Ang id na nagamit ulit pagkatapos maalis ang laman
        // ng macro_output ay ibang order: hindi ito tatawagan. Ang paghahambing at ang PSID ay galing sa iisang basa. Null = iba.
        $refused = match (true) {
            !$order => 'order_gone',
            (int) $order->same_time !== 1 => 'order_changed',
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

    /** Ang hawak ng address, ang puwesto, ang pause ng page, ang pagkuha ng row, ang tawag at ang resulta. */
    private function call(object $s, MacroOutput $order, array $to, string $target, string $ref): void
    {
        $locks = [];
        try {
            try {
                $gate = $this->gate($s, (string) $to['url'], $locks);
            } catch (Throwable $e) {
                // Walang cache = walang bantay sa dami ng tawag, kaya walang tawag.
                self::fault('limit', $e);
                $this->move($s, self::WAITING, ['next_at' => self::now() + self::CACHE_DOWN_SECONDS]);

                return;
            }
            if ($gate['go'] === false) {
                $this->move($s, $gate['state'], ['next_at' => min($gate['next'], (int) $s->event_time + self::MAX_AGE)]);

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
            $this->record($s, $answer, $target, $locked, $gate, (string) $to['url']);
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
     * Ang hawak ng address, ang puwesto (hindi naghihintay) at ang pause ng page; ang hawak at ang pause ay sinusuri bago ang
     * puwesto at pagkatapos nito. Pagkatapos ng pause, ang order lang na pinili ng sweep (trial_at) ang sinusubukan; ang iba ay
     * naghihintay. Ang piniling walang puwesto ay nananatiling subok ng page. Binabasa ulit ang pause sa ilalim ng lock ng page, at
     * inilalagay ang susunod na 30 minuto bago ang tawag. Kaya isang tawag lang kada page kada 30 minuto, anuman ang sagot, hanggang
     * may tagumpay na mag-alis ng pause.
     *
     * Ang turno ng address ay kinukuha bago ang 30 minuto ng page: ang naharang ng address ay hindi gumagamit ng subok ng page, at
     * ang order na may dalawang subok ay iisang tawag para sa pareho. Walang naghihintay ng isa habang hawak ang isa pa: ang
     * naharang ay umaalis agad, at ang turno ng address na hindi nagamit ay lumilipas pagkalipas ng 120 s.
     * @param array<int, \Illuminate\Contracts\Cache\Lock> $locks ang mga nakuhang lock
     * @return array{go: bool, state?: string, next?: int, pause?: ?int, hold?: ?string} pause = ang 30 minutong inilagay ng subok
     *   ng page; hold = ang id ng subok ng address
     */
    private function gate(object $s, string $url, array &$locks): array
    {
        $paused = ['go' => false, 'state' => self::PAUSED, 'next' => (int) $s->event_time + self::MAX_AGE];
        $busy = ['go' => false, 'state' => self::WAITING, 'next' => self::now() + self::BUSY_SECONDS];
        $key = self::pauseKey((string) $s->page_id);
        $waits = fn (mixed $until): bool => $until !== null && ((int) $until > self::now() || $s->trial_at === null);
        if ($waits(Cache::get($key))) return $paused;
        if (($held = self::heldUntil($url)) !== null) return $this->blocked($s, $url, $held);
        if (!$this->place($s, $locks)) return $busy;
        $until = Cache::get($key);
        if ($waits($until)) return $paused;
        if ($until !== null) {
            $trial = Cache::lock('purchase-events:trial:' . $s->page_id, self::PLACE_SECONDS);
            if (!$trial->get()) return $busy;
            $locks[] = $trial;
            $until = Cache::get($key);
            if ($waits($until)) return $paused;
        }
        [$hold, $held] = self::takeHold($url);
        if ($held !== null) return $this->blocked($s, $url, $held);
        if ($until !== null) {
            $until = self::now() + self::PAUSE_SECONDS;
            Cache::put($key, $until, self::PAGE_STATE_SECONDS);
        }

        return ['go' => true, 'pause' => $until, 'hold' => $hold];
    }

    /**
     * Isa sa dalawang puwesto. Habang may subok na naghihintay ng puwesto, sa kanya ang huli; ang iba (pati ang ibang subok) ay sa
     * una lang, kaya gumagalaw pa rin sila. Ang unang naghintay ang may turno hanggang makakuha siya (Cache::add).
     */
    private function place(object $s, array &$locks): bool
    {
        $turn = Cache::get(self::TURN_KEY);
        $mine = $turn !== null && (int) $turn === (int) $s->macro_output_id;
        for ($i = 1; $i <= ($turn === null || $mine ? self::PLACES : self::PLACES - 1); $i++) {
            $lock = Cache::lock(self::placeKey($i), self::PLACE_SECONDS);
            if (!$lock->get()) continue;
            $locks[] = $lock;
            if ($mine) Cache::forget(self::TURN_KEY);

            return true;
        }
        if ($s->trial_at !== null) Cache::add(self::TURN_KEY, (int) $s->macro_output_id, self::TURN_SECONDS);

        return false;
    }

    /** Ang pagbabago ng shared na estado (hawak, pause): isa-isa, hanggang 2 s ang hintay. Walang lock = $else. */
    private static function locked(Closure $do, Closure $else): mixed
    {
        try {
            return Cache::lock('purchase-events:state', 10)->block(2, $do);
        } catch (LockTimeoutException) {
            return $else();
        }
    }

    private static function hold(string $url): ?array
    {
        $hold = Cache::get(self::holdKey($url));

        return is_array($hold) ? $hold : null;
    }

    /** Hanggang kailan walang tawag sa address, o null (walang hawak, o puwede na ang isang subok). */
    private static function heldUntil(string $url): ?int
    {
        $until = self::hold($url)['until'] ?? null;

        return $until !== null && $until > self::now() ? $until : null;
    }

    /**
     * Ang turno ng address kapag lumipas na ang hawak: isa lang ang nakakakuha, at may 120 s siya (mas mahaba sa job). Kung
     * napatay siya, isa pang order ang susubok pagkatapos.
     * @return array{0: ?string, 1: ?int} [id ng subok (null = walang hawak), hanggang kailan naharang (null = puwedeng tumawag)]
     */
    private static function takeHold(string $url): array
    {
        if (self::hold($url) === null) return [null, null];

        return self::locked(function () use ($url) {
            $hold = self::hold($url);
            if ($hold === null) return [null, null];
            if ($hold['until'] > self::now()) return [null, $hold['until']];
            $id = Str::random(16);
            Cache::put(self::holdKey($url), ['id' => $id, 'until' => self::now() + self::PLACE_SECONDS] + $hold, self::PAGE_STATE_SECONDS);

            return [$id, null];
        }, fn () => [null, self::now() + self::BUSY_SECONDS]);
    }

    /**
     * Naharang ng address, walang nagamit na subok. Ang subok ng page ay bumabalik sa mga naka-pause (hindi nito hinaharangan ang mga
     * subok ng ibang address), at pipiliin ulit pagkatapos ng hawak. Ang iba ay may kanya-kanyang oras, 2 s ang pagitan: hindi
     * napupuno ng isang address ang bawat takbo ng sweep.
     */
    private function blocked(object $s, string $url, int $until): array
    {
        if ($s->trial_at !== null) {
            Cache::put(self::laterKey((string) $s->page_id), $until, self::PAGE_STATE_SECONDS);

            return ['go' => false, 'state' => self::PAUSED, 'next' => (int) $s->event_time + self::MAX_AGE];
        }

        return ['go' => false, 'state' => self::WAITING, 'next' => self::locked(function () use ($url, $until) {
            $next = max($until, (int) Cache::get(self::slotKey($url)));
            Cache::put(self::slotKey($url), $next + self::HOLD_GAP, self::PAGE_STATE_SECONDS);

            return $next;
        }, fn () => $until)];
    }

    /**
     * Ang epekto ng sagot sa hawak ng address. Walang hawak nang nagsimula ang tawag ($id null): ang hindi tiyak ay nagsisimula ng
     * hawak kung wala pa (Cache::add), at wala nang iba. Ang subok ng address: siya lang, at habang siya pa ang may turno, ang
     * nakakapag-alis nito (GOOD) o nakakapagpatagal (BAD). Ang iba pang sagot ay parehong tagal ulit.
     */
    private static function settle(string $url, ?string $id, ?string $effect): void
    {
        if ($id === null && $effect !== self::BAD) return;
        try {
            $start = fn () => Cache::add(self::holdKey($url), ['id' => Str::random(16), 'step' => 0, 'until' => self::now() + self::HOLD_STEPS[0]], self::PAGE_STATE_SECONDS);
            // Walang lock: ang simula ay ligtas pa rin (Cache::add), at ang 120 s ng subok ang naiiwan.
            self::locked(function () use ($url, $id, $effect, $start) {
                $hold = self::hold($url);
                if ($hold === null) {
                    if ($effect !== self::BAD || !$start()) return;
                    $all = [hash('sha256', $url) => true] + (array) Cache::get(self::HOLDS_KEY, []);
                    Cache::put(self::HOLDS_KEY, array_slice($all, 0, self::HOLDS, true), self::PAGE_STATE_SECONDS);
                } elseif ($id !== null && $hold['id'] === $id) {
                    if ($effect === self::GOOD) {
                        Cache::forget(self::holdKey($url));
                        Cache::forget(self::slotKey($url));

                        return;
                    }
                    $step = min($hold['step'] + ($effect === self::BAD ? 1 : 0), count(self::HOLD_STEPS) - 1);
                    Cache::put(self::holdKey($url), ['id' => Str::random(16), 'step' => $step, 'until' => self::now() + self::HOLD_STEPS[$step]], self::PAGE_STATE_SECONDS);
                }
            }, fn () => $effect === self::BAD && $start());
        } catch (Throwable $e) {
            self::fault('hold', $e);
        }
    }

    /**
     * Para sa panel: ilang address ang hawak, at kailan ang susunod na subok ("now" kapag puwede na). Walang address o key.
     * @return ?array{addresses: int, next: string}
     */
    private static function holds(): ?array
    {
        try {
            $hashes = array_keys((array) Cache::get(self::HOLDS_KEY, []));
            $holds = $hashes ? array_filter(Cache::many(array_map(fn ($h) => 'purchase-events:hold:' . $h, $hashes)), 'is_array') : [];
            if (!$holds) return null;
            $next = min(array_column($holds, 'until'));

            return ['addresses' => count($holds), 'next' => $next <= self::now() ? 'now' : Carbon::createFromTimestamp($next, 'Asia/Manila')->format('H:i')];
        } catch (Throwable $e) {
            self::fault('hold', $e);

            return null;
        }
    }

    /**
     * Ang isang tawag. Walang ulit saanman: walang redirect, walang retry ng Laravel, walang kusang ulit ng Guzzle (kapag
     * walang error at walang sagot, o cURL error 65: _curl_retries), at sariling bagong koneksyon (umuulit ang cURL ng POST kapag
     * nagsara ang muling ginamit na koneksyon). Ang katawan ay binabasa hanggang 64 KB lang: ang write function ay tumatanggi sa
     * susunod na piraso, kaya pinuputol ng cURL ang download. Ang stream option ng Guzzle ay hindi ginagamit: ibang handler iyon,
     * na walang kabuuang 60 s.
     * @return array{status: ?int, body: string, too_large: bool, url: string} status null = walang sagot
     */
    private function post(array $to, string $pageId, array $body): array
    {
        $url = GatewayProvider::pageEndpoint($to['url'], $pageId, 'purchase-events');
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
                ->post($url, $body);
            // Sa tunay na tawag, ang katawan ay nasa $text at blangko ang sa response; sa fake ng Laravel, baligtad.
            if ($text === '') $text = $res->body();

            return ['status' => $res->status(), 'body' => $text, 'too_large' => $tooLarge || strlen($text) > self::MAX_BODY, 'url' => $url];
        } catch (Throwable) {
            return ['status' => null, 'body' => '', 'too_large' => $tooLarge, 'url' => $url]; // ang mensahe ay maaaring may laman ng tawag: hindi iniuulat
        }
    }

    /**
     * Ang resulta, kapag ang subok na ito pa ang hawak ng row (hindi bumababa ang attempts). Ang "sent" lang ang nakakapagpalit
     * din ng failed:unconfirmed, at ng parehong subok lang: wala nang ibang subok na puwedeng magsimula. Ang nahuling sagot ay
     * walang epekto sa pause ng page o sa hawak ng address.
     * @param array{go: bool, pause?: ?int, hold?: ?string} $gate
     */
    private function record(object $s, array $answer, string $target, bool $locked, array $gate, string $url): void
    {
        $a = self::read($answer);
        $values = ['http_status' => $answer['status'], 'error_code' => $a['code'], 'meta_code' => $a['meta_code'], 'meta_subcode' => $a['meta_subcode']];
        if ($a['result'] === self::SENT) {
            $sent = fn (string $from): bool => DB::table(self::TABLE)->where('macro_output_id', $s->macro_output_id)->where('state', $from)
                ->where('attempts', $s->attempts)->update(['state' => self::SENT, 'next_at' => null, 'failed_at' => null, 'sent_at' => now(), 'updated_at' => now()] + $values) === 1;
            if ($sent(self::SENDING)) {
                $this->pageWorks((string) $s->page_id, $gate['pause']);
                self::settle($url, $gate['hold'], $a['address']);
            } else {
                $sent(self::UNCONFIRMED);
            }

            return;
        }
        if (in_array($a['result'], [self::HELD, self::HELD_HERE], true)) {
            // Ang kilalang code lang ang nagpapalaya ng address, at kung wala pang sagot na nag-lock nito nang buo.
            $moved = $this->move($s, self::WAITING, ['target' => $a['result'] === self::HELD && !$locked ? substr($target, 0, 8) : $target,
                'failed_at' => self::now(), 'next_at' => self::now() + self::PAUSE_SECONDS] + $values);
        } else {
            $moved = $this->move($s, $a['result'], $values);
        }
        if (!$moved) return;
        self::settle($url, $gate['hold'], $a['address']);
        // Ang ibang 404 ay hindi tiyak, pero binibilang sa pause: hindi nauubos ang mga order sa maling address.
        if (in_array($a['result'], [self::HELD, self::HELD_HERE, self::SETUP], true) || ($answer['status'] === 404 && $a['result'] === self::UNCONFIRMED)) {
            $this->setupFailed((string) $s->page_id, (string) $a['code'], $gate['pause'] !== null);
        }
    }

    /**
     * Ang sagot ng gateway (071), na hindi pinagkakatiwalaan: ang HTTP status, error.code, status, meta_code at meta_subcode lang,
     * sinuri ang uri at haba. Ang hindi napatunayan ay failed:unconfirmed.
     * - 429: karaniwang sagot ng Laravel (walang sariling code ng 071), kaya hindi ito makikilala sa sagot ng isang proxy.
     * - 502 na may code ng Meta: ang problema sa setup lang ang kinikilala. Ang rate limit at ang iba ay hindi tiyak: kapag may
     *   error, inaalis ng 071 (PurchaseEvents::refused) ang HTTP status at ang events_received ng Meta, at null ang isinasagot.
     * - 404 na walang kilalang code: ang eksaktong sagot na walang ganitong route (noRoute) lang ang hawak.
     * Ang address: GOOD = napatunayang sagot ng 071; BAD = hindi tiyak na maaaring problema ng buong address; null = malinaw ang
     * sagot pero hindi patunay na maayos ang gateway (kasama ang in_progress: ang lock ng 071 ay sa isang order lang).
     * @return array{result: string, code: ?string, meta_code: ?int, meta_subcode: ?int, address: ?string} result: isang estado, HELD o HELD_HERE
     */
    private static function read(array $answer): array
    {
        $out = fn (string $result, ?string $code, ?string $address, ?int $meta = null, ?int $sub = null) => ['result' => $result, 'code' => $code, 'meta_code' => $meta, 'meta_subcode' => $sub, 'address' => $address];
        $http = $answer['status'];
        if ($answer['too_large']) {
            return $out(self::UNCONFIRMED, match (true) {
                $http !== null && $http >= 200 && $http < 300 => 'not_confirmed',
                $http === 404 => 'http_404',
                default => 'too_large',
            }, self::BAD);
        }
        if ($http === null) return $out(self::UNCONFIRMED, 'no_answer', self::BAD);

        $json = json_decode($answer['body'], true);
        $json = is_array($json) ? $json : [];
        $code = is_array($json['error'] ?? null) ? ($json['error']['code'] ?? null) : null;
        $code = in_array($code, self::CODES, true) ? $code : null;

        if ($http === 200 && ($json['status'] ?? null) === 'sent') return $out(self::SENT, null, self::GOOD);
        if ($code !== null && (self::REFUSALS[$code] ?? null) === $http) return $out(self::HELD, $code, self::GOOD);
        if ($http === 404 && $answer['body'] === self::noRoute($answer['url'])) return $out(self::HELD_HERE, self::NO_ROUTE, null);
        if ($http === 401 || $http === 403) return $out(self::SETUP, 'http_' . $http, self::BAD);
        if ($http === 422) {
            return in_array($code, ['page_not_connected', 'page_not_sendable'], true) ? $out(self::FAILED, $code, self::GOOD) : $out(self::FAILED, 'http_422', null);
        }
        if ($http === 502 && self::metaRefused($json)) {
            [$meta, $sub] = [$json['meta_code'], $json['meta_subcode']];
            if (in_array($meta, self::META_TOKEN, true)) return $out(self::SETUP, 'meta_token', self::GOOD, $meta, $sub);
            if (in_array($meta, self::META_PERMISSION, true) || ($meta >= 200 && $meta <= 299)) return $out(self::SETUP, 'meta_permission', self::GOOD, $meta, $sub);

            return $out(self::UNCONFIRMED, 'http_502', self::GOOD, $meta, $sub);
        }
        if ($http === 409 && $code === 'in_progress') return $out(self::UNCONFIRMED, 'in_progress', null);

        return $out(self::UNCONFIRMED, match (true) {
            $http >= 200 && $http < 300 => 'not_confirmed',
            $http >= 300 && $http < 400 => 'redirect',
            default => 'http_' . $http,
        }, self::BAD);
    }

    /**
     * Ang buong sagot ng gateway kapag wala itong route na ito (Laravel v12.69.3 sa composer.lock ng 2e53657b, walang debug):
     * AbstractRouteCollection::handleMatchedRoute, Handler::convertExceptionToArray at prepareJsonResponse. Bawat byte ay dapat
     * pareho; kapag iba ang path na nakikita ng gateway (hal. may prefix), walang hawak.
     */
    private static function noRoute(string $url): string
    {
        return (string) json_encode(['message' => 'The route ' . trim((string) parse_url($url, PHP_URL_PATH), '/') . ' could not be found.'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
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

    /**
     * Gumana ang page: 0 ulit ang bilang, at wala nang pause kung ito ang inilagay ng mismong subok ($own). Ang ibang pause ay
     * nagsimula pagkatapos ng simula ng tawag: nananatili, kasama ang bilang. Walang lock = walang inaalis.
     */
    private function pageWorks(string $pageId, ?int $own): void
    {
        try {
            self::locked(function () use ($pageId, $own) {
                $now = Cache::get(self::pauseKey($pageId));
                if ($now !== null && (int) $now !== $own) return;
                Cache::forget(self::failsKey($pageId));
                Cache::forget(self::pauseKey($pageId));
            }, fn () => null);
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
            $pause = fn () => Cache::put(self::pauseKey($pageId), self::now() + self::PAUSE_SECONDS, self::PAGE_STATE_SECONDS);
            self::locked($pause, $pause); // walang lock = naka-pause pa rin
            Cache::add(self::alertKey($pageId), ['at' => self::now(), 'cause' => $cause], 2 * 86400);
        } catch (Throwable $e) {
            self::fault('pause', $e);
        }
    }

    /**
     * Kada minuto, isa-isa (lock). Ang sending na lampas na sa oras ay failed:unconfirmed, kahit nakapatay ang site: hindi ito
     * kailanman bumabalik sa queue. Kapag nakapatay ang site, ang mga naghihintay ay skipped:off. Kung hindi, hanggang 200 job:
     * hanggang 100 mula sa mga naka-pause (release), saka ang mga oras na (laging 50 man lang), saka hanggang 50 na dagdag na job
     * ng mga nawalan ng job (againRoom). Ang lampas na sa 6 na araw ay pangwakas, walang job. Humihinto ito pagkalipas ng
     * $seconds (sinusuri sa pagitan ng mga query, at ang mga pangalan ay hanggang kalahati lang): mas maikli sa lock nito. Ang
     * hindi naabot ay sa susunod na takbo.
     * @return array{queued: int, freed: int, failed: int, off: int}
     */
    public function sweep(int $seconds = self::SWEEP_SECONDS): array
    {
        $out = ['queued' => 0, 'freed' => 0, 'failed' => 0, 'off' => 0];
        if (!self::ready()) return $out;
        $lock = Cache::lock('purchase-events:sweep', self::SWEEP_LOCK_SECONDS);
        if (!$lock->get()) return $out;
        $this->until = hrtime(true) + $seconds * 1e9;
        try {
            return $this->sweepNow($out, $seconds);
        } finally {
            $this->until = INF;
            $lock->release();
        }
    }

    private function timeUp(): bool
    {
        return hrtime(true) >= $this->until;
    }

    private function sweepNow(array $out, int $seconds): array
    {
        $now = self::now();
        foreach ($this->due(self::SENDING, $now, self::SWEEP_LIMIT) as $s) if (!$this->timeUp()) $out['failed'] += (int) $this->move($s, self::UNCONFIRMED, ['error_code' => 'no_result']);
        if (self::since() === null) {
            $open = DB::table(self::TABLE)->whereIn('state', [self::WAITING, self::PAUSED, self::QUEUED])->limit(self::SWEEP_LIMIT)->pluck('macro_output_id');
            $out['off'] = $this->stop($open->all(), [self::WAITING, self::PAUSED, self::QUEUED]);

            return $out;
        }
        foreach ($this->due(self::PAUSED, $now, self::SWEEP_LIMIT) as $s) {
            if ($this->timeUp()) return $out;
            $out['failed'] += (int) $this->move($s, self::FAILED, ['error_code' => 'too_old']);
        }
        $this->stopOffNames($out, hrtime(true) + $seconds * 0.5e9);
        if ($this->timeUp()) return $out;
        $this->fromPause($now, $out);
        foreach ($this->due(self::WAITING, $now, self::SWEEP_LIMIT - self::AGAIN_LIMIT - $out['queued']) as $s) {
            if ($this->timeUp()) return $out;
            if (self::tooOld($s)) $out['failed'] += (int) $this->move($s, self::FAILED, ['error_code' => 'too_old']);
            else $out['queued'] += (int) $this->requeue($s);
        }
        $room = self::AGAIN_LIMIT - DB::table(self::TABLE)->where('again_at', '>', $now - self::AGAIN_SECONDS)->count();
        foreach ($this->due(self::QUEUED, $now, self::AGAIN_LIMIT) as $s) {
            if ($this->timeUp()) return $out;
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
     * nang pause: hati-hati, ang may pinakalumang order muna. Isang query ng page, isa ng mga subok, at isang basa ng cache para sa mga page.
     * Ang page na naharang ng address nito ay pipiliin ulit pagkatapos ng hawak (laterKey), at ang pila ay ayon sa oras na iyon:
     * hindi nito nauunahan palagi ang mga page ng ibang address.
     */
    private function fromPause(int $now, array &$out): void
    {
        // Ang mga subok na walang nakuhang puwesto ang mauuna, ang pinakamatagal muna, at walang bagong pipiliin hanggang tumakbo
        // ang mga ito: kung hindi, laging nauunahan ng bago ang luma kapag mas marami ang worker kaysa sa dalawang puwesto.
        $trials = DB::table(self::TABLE)->whereNotNull('trial_at')->orderBy('trial_at')->orderBy('page_id')->limit(self::GROUPS)->get();
        $blocked = $trials->where('state', self::WAITING);
        // Ang turno ng order na hindi na subok (natapos, pinatay, naharang ng address) ay inaalis.
        $turn = Cache::get(self::TURN_KEY);
        if ($turn !== null && !$trials->contains(fn ($t) => (int) $t->macro_output_id === (int) $turn)) Cache::forget(self::TURN_KEY);
        foreach ($blocked as $s) {
            if ($this->timeUp()) return;
            if ((int) $s->next_at <= $now) $out['queued'] += (int) $this->requeue($s);
        }
        $trying = $trials->pluck('page_id')->flip();

        $pages = DB::table(self::TABLE)->where('state', self::PAUSED)->groupBy('state', 'page_id')->selectRaw('page_id, MIN(macro_output_id) AS first_id')
            ->orderBy('first_id')->limit(self::GROUPS)->get();
        if ($pages->isEmpty()) return;
        $state = Cache::many($pages->flatMap(fn ($p) => [self::pauseKey($p->page_id), self::laterKey($p->page_id)])->all());
        $until = fn (object $p) => $state[self::pauseKey($p->page_id)] ?? null;
        $ready = fn (object $p): int => max((int) $until($p), (int) ($state[self::laterKey($p->page_id)] ?? 0));

        $ended = $pages->filter(fn ($p) => $until($p) !== null && $ready($p) <= $now && !isset($trying[$p->page_id]))
            ->sort(fn ($a, $b) => [$ready($a), $a->first_id] <=> [$ready($b), $b->first_id]);
        foreach ($ended->take($blocked->isEmpty() ? max(0, self::TRIALS - count($trying)) : 0) as $p) {
            if ($this->timeUp()) return;
            foreach ($this->oldest($p->page_id, 1) as $s) $out['queued'] += (int) $this->requeue($s, ['trial_at' => $now]);
        }

        $left = intdiv(self::SWEEP_LIMIT, 2) - $out['queued'];
        $open = $pages->filter(fn ($p) => $until($p) === null)->values();
        foreach ($open as $i => $p) {
            if ($left < 1 || $this->timeUp()) break;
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
     * hindi nila nahaharangan ang iba. Ang settings ay binabasa nang 200 pangalan bawat beses (PageSettings::preload), at
     * ginagamit agad habang nasa memo pa. Humihinto sa $until (hrtime).
     */
    private function stopOffNames(array &$out, float $until): void
    {
        $left = self::SWEEP_LIMIT;
        foreach ([self::WAITING, self::PAUSED] as $state) {
            $names = DB::table(self::TABLE)->where('state', $state)->groupBy('state', 'page_name')->select('page_name')->limit(self::GROUPS)->pluck('page_name');
            foreach ($names->chunk(self::NAMES) as $batch) {
                if (hrtime(true) >= $until) return;
                $this->settings->preload($batch->map(fn ($n) => (string) $n)->all());
                $off = $batch->reject(fn ($n) => $this->on((string) $n));
                foreach ($off as $name) {
                    if ($left < 1 || hrtime(true) >= $until) return;
                    $left -= $this->stopOffName($state, (string) $name, $left, $out);
                }
            }
        }
    }

    /** @return int ilang order ang binasa */
    private function stopOffName(string $state, string $name, int $left, array &$out): int
    {
        $ids = DB::table(self::TABLE)->where('state', $state)->where('page_name', $name)->orderBy('macro_output_id')->limit($left)->pluck('macro_output_id')->all();
        $now = MacroOutput::query()->whereKey($ids)->pluck('PAGE', 'id');
        $this->settings->preload($now->map(fn ($p) => (string) $p)->unique()->values()->all());
        $gone = array_values(array_diff($ids, $now->keys()->all()));
        if ($gone) {
            $out['failed'] += DB::table(self::TABLE)->whereIn('macro_output_id', $gone)->where('state', $state)
                ->update(['state' => self::FAILED, 'error_code' => 'order_gone', 'next_at' => null, 'trial_at' => null, 'failed_at' => self::now(), 'updated_at' => now()]);
        }
        foreach ($now->mapToGroups(fn ($page, $id) => [(string) $page => $id]) as $page => $of) {
            if (!$this->on((string) $page)) $out['off'] += $this->stop($of->all(), [$state]);
            else DB::table(self::TABLE)->whereIn('macro_output_id', $of->all())->update(['page_name' => mb_substr((string) $page, 0, 255)]);
        }

        return count($ids);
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
            'http_404' => 'Not confirmed: the address answered HTTP 404, but not as the gateway does',
            self::NO_ROUTE => 'The gateway address has no purchase events (HTTP 404)',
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
     * Ang unconfirmed: ilan, at kung kailan ang huli. Ang holds ay kasalukuyan, hindi naka-cache.
     * @return array{since: ?string, holds: ?array{addresses: int, next: string}, pages_on: int, unconfirmed: ?array{today: int, week: int, last: string}, counts: array<string, array{today: int, week: int}>, oldest_wait: ?int, problems: array<int, array{page: string, cause: string, count: int, last: string}>}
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

        return ['since' => self::since()?->setTimezone('Asia/Manila')->format('Y-m-d H:i'), 'holds' => self::holds(), 'pages_on' => $numbers['pages_on'], 'unconfirmed' => $numbers['unconfirmed'], 'counts' => $numbers['counts'],
            'oldest_wait' => $numbers['oldest'] === null ? null : max(0, self::now() - (int) $numbers['oldest']), 'problems' => $numbers['problems']];
    }
}
