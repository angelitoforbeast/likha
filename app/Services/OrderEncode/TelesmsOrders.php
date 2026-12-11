<?php

namespace App\Services\OrderEncode;

use App\Jobs\SendOrderToTelesms;
use App\Models\MacroOutput;
use App\Models\OrderEncode;
use App\Services\Chatbot\ForbeastSite;
use App\Services\OrderPhone;
use App\Services\PageSettings;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Spec 314: ang bawat bagong order (macro_output row, mula sa apat na daan: Upload to macro, Encode order, at ang dalawang
 * import ng sheet) ay ipinapadala sa TeleSMS, na tumatawag sa customer para sa confirmation. Isang POST kada row
 * (external_id <site>-mo-<id>, ang ref ng ForbeastOrders), sa sariling job pagkatapos ng commit, kaya ang paggawa ng order ay
 * hindi kailanman naghihintay o pumapalya dahil sa TeleSMS.
 *
 * Ang estado ay nasa sariling table (macro_output_telesms, isang row kada order, amendment 314-1), hindi sa macro_output:
 * may FULLTEXT index ang macro_output kaya walang instant na ALTER doon, at walang sulat sa macro_output kailanman (ang
 * updated_at nito ay binabasa ng mga ?since=). Ang INSERT sa primary key ang bantay na isang beses lang naka-queue ang row;
 * ang bawat sulat pagkatapos ay kondisyonal sa dating estado, kaya ang dobleng dispatch o lumang job ay walang nagagalaw.
 *
 * Mga bantay laban sa pagtawag sa lumang order: walang go-live = walang ipinapadala; ang row na nagawa bago ang go-live, o
 * may TIMESTAMP na lampas 24 oras, sa hinaharap, o hindi mabasa, ay hindi ipinapadala at walang estado.
 * Ang sagot ng TeleSMS ay untrusted: ang status, ang reason at ang pangalan ng mga field lang ang binabasa, nililinis.
 *
 * Spec 319: ang row na gawa ng encode flow (Upload to macro, Encode order) ay "waiting" hanggang final ang resulta ng encode
 * (ang encode, saka si Astra kapag tumakbo): ang row ay nagagawa bago maisulat ng encode ang address, at ang TeleSMS ay ang unang
 * kopya lang ang tinatanggap. Ang release() (waiting → queued, isang kondisyonal na UPDATE) ang nagpapadala, isang beses lang:
 * mula sa resulta ng encode (encoded()), sa backstop job ilang minuto pagkatapos ng row, o sa sweep ng telesms:orders-resume.
 *
 * Spec 320: ang row ng dalawang import ng sheet ay "waiting" din, at inilalabas ng parehong release() ilang segundo pagkatapos
 * ng insert (importWaitSeconds): ang phone ay napupunan o naaayos pagkatapos ng insert, kaya hinuhusgahan ito sa padala.
 */
class TelesmsOrders
{
    public const TABLE = 'macro_output_telesms';
    public const PROVIDER = 'telesms';
    public const KEY = 'order_calls';

    public const QUEUED = 'queued';
    /** Spec 319: naghihintay ng final na resulta ng encode (o ng backstop) bago ipadala. */
    public const WAITING = 'waiting';
    public const SENT = 'sent';
    public const PAUSED = 'paused';
    public const GAVE_UP = 'gave_up';
    public const INVALID_PHONE = 'skipped:invalid_phone';
    public const CANNOT_PROCEED = 'skipped:cannot_proceed';
    public const PAGE_OFF = 'skipped:page_off';
    public const NO_NAME = 'skipped:no_name';
    public const FAILED = 'failed';
    /** Spec 368c D9: the order's page belongs to no company (two or more companies active); resendable once linked. */
    public const NO_COMPANY = 'failed:no_company';
    public const SKIPPED = 'skipped';

    public const PATH = '/api/v1/voice-notices/orders';
    public const PAUSE_KEY = 'telesms-orders:paused';
    /** May mga naka-pause pa: ang bawat tinanggap ay nagpapadala ulit ng isang batch nila, hanggang maubos. */
    public const PAUSED_ROWS_KEY = 'telesms-orders:has-paused';
    // Spec 368c-5 (question 2): both flags are per company (pauseKey(), pausedRowsKey()): each company sends with its own TeleSMS
    // key, so one company's refused key pauses only its own orders. The server's company keeps these names.
    private const READY_KEY = 'telesms-orders:ready';

    private const STATE_LENGTH = 191;
    private const COLUMNS = ['id', 'PAGE', 'FULL NAME', 'fb_name', 'PHONE NUMBER', 'ITEM_NAME', 'COD', 'TIMESTAMP', 'STATUS', 'created_at',
        'PROVINCE', 'CITY', 'BARANGAY', 'ADDRESS', 'SHOP DETAILS', 'shop_details'];

    /** Spec 316: ang lugar ng order (field ng kontrata => [column, haba]); ang blangko ay hindi ipinapadala. */
    private const PLACES = ['province' => ['PROVINCE', 120], 'city' => ['CITY', 120], 'barangay' => ['BARANGAY', 120], 'address' => ['ADDRESS', 255]];

    /**
     * Spec 316: ang mga linya ng SHOP DETAILS na ipinapadala bilang details (ang pinili ng customer: ang pangalan ng item sa
     * JNT dashboard, ang presyo at ang dami). Ang ibang linya (PAGE, at anumang tina-type) ay hindi kailanman ipinapadala, at
     * walang ibang column ng macro_output ang napupunta sa details (usapan, AI, PSID, ad, log, status).
     */
    public const DETAIL_LINES = ['ITEM', 'PRICE', 'QUANTITY'];
    /** Ang kontrata ng details (TeleSMS 077). */
    private const DETAILS_MAX = 40;
    private const DETAIL_KEY_LENGTH = 40;
    private const DETAIL_VALUE_LENGTH = 500;

    public function __construct(private PageSettings $settings)
    {
    }

    public static function configured(): bool
    {
        return trim((string) \App\Support\CompanyConfig::get('services.telesms.url')) !== '' && trim((string) \App\Support\CompanyConfig::get('services.telesms.order_feed_key')) !== '';
    }

    /** Ang go-live: ang mga row na nagawa mula noon lang. null = nakapatay. */
    public static function since(): ?Carbon
    {
        $raw = trim((string) config('telesms.order_feed.since'));
        if ($raw === '') return null;
        try {
            return Carbon::parse($raw, 'Asia/Manila');
        } catch (Throwable) {
            return null;
        }
    }

    public static function retryHours(): int
    {
        return max(1, (int) config('telesms.order_feed.retry_hours', 6));
    }

    public static function pauseMinutes(): int
    {
        return max(1, (int) config('telesms.order_feed.pause_minutes', 15));
    }

    /**
     * Spec 319: ang backstop, segundo mula sa pagkagawa ng row: ang order na hindi nagka-final na resulta ng encode (Astra busy,
     * pumalya, nawalang job) ay ipinapadala pa rin, kung ano ang laman ng row noon. Ang tawag ay manu-mano (Held) sa TeleSMS, kaya
     * ang ilang minuto ay walang gastos; ang encode at si Astra ay karaniwang tapos sa loob ng 1 minuto.
     */
    public static function backstopSeconds(): int
    {
        return max(30, (int) config('telesms.order_feed.backstop_seconds', 300));
    }

    /**
     * Spec 320: segundo mula sa insert ng import ng sheet bago ipadala ang row (ang phone ay napupunan o naaayos pagkatapos ng
     * insert). Hindi bababa sa 30 (hindi kailanman sa mismong insert) at hindi lalampas sa backstop (ang sweep ay sumusunod doon).
     */
    public static function importWaitSeconds(): int
    {
        return min(self::backstopSeconds(), max(30, (int) config('telesms.order_feed.import_wait_seconds', 90)));
    }

    /** Ang sweep ay naghihintay pa nang ganito pagkatapos ng backstop, para ang buhay na backstop job ang mauna. */
    private const SWEEP_GRACE_SECONDS = 120;

    private static function resumeBatch(): int
    {
        return max(1, (int) config('telesms.order_feed.resume_batch', 500));
    }

    /** Naroon na ang table (ang true lang ang tinatandaan, 10 minuto: ang deploy na nauna ang code sa migration ay susubok ulit). */
    public static function ready(): bool
    {
        if (Cache::get(self::READY_KEY)) return true;
        $ok = Schema::hasTable(self::TABLE);
        if ($ok) Cache::put(self::READY_KEY, true, now()->addMinutes(10));

        return $ok;
    }

    /** Naka-on ba ang page (page_settings telesms.order_calls = on)? Walang setting = off. */
    public function on(string $page): bool
    {
        return trim($page) !== '' && strtolower(trim((string) $this->settings->get($page, self::PROVIDER, self::KEY))) === 'on';
    }

    /** Ang TIMESTAMP ng row (H:i d-m-Y, oras ng Manila); null kapag hindi mabasa. */
    public static function orderedAt(?string $timestamp): ?Carbon
    {
        $t = trim((string) $timestamp);
        if (!preg_match('/^\d{2}:\d{2} \d{2}-\d{2}-\d{4}$/', $t)) return null;
        try {
            $at = Carbon::createFromFormat('!H:i d-m-Y', $t, 'Asia/Manila');
        } catch (Throwable) {
            return null;
        }

        return $at && $at->format('H:i d-m-Y') === $t ? $at : null;
    }

    /**
     * Bago ba ang order: nagawa ang row mula sa go-live, at ang TIMESTAMP ay hindi lampas sa max_age_hours at hindi rin lampas
     * ng isang oras sa hinaharap (hal. maling taon sa sheet: hindi alam kung kailan talaga ang order, kaya hindi tinatawagan).
     */
    public static function fresh(MacroOutput $row): bool
    {
        $since = self::since();
        $at = self::orderedAt($row->TIMESTAMP);
        if ($since === null || !$row->created_at || $row->created_at->lt($since) || $at === null) return false;

        return $at->gte(now()->subHours(max(1, (int) config('telesms.order_feed.max_age_hours', 24)))) && $at->lte(now()->addHour());
    }

    /**
     * Tinatawag pagkatapos maisulat ang bagong row ng order. Ang lahat (ang basa ng setting, ang INSERT at ang dispatch) ay
     * pagkatapos ng commit ng daan: ang transaction ng paggawa ng order ay hindi kailanman ginagalaw, pinapahaba o
     * pinapabagsak, at ang na-rollback na order ay walang padala. Walang transaction = ngayon na.
     */
    public function queue(MacroOutput $row): void
    {
        DB::afterCommit(fn () => $this->queueNow($row));
    }

    /**
     * Spec 319: ang row ng encode flow (LiveOrder): parehong mga bantay at parehong INSERT, pero "waiting" hanggang final ang
     * resulta ng encode, at ang job lang ay ang backstop. Ang phone ay hinuhusgahan sa padala (maaari pa itong ayusin ng encode).
     */
    public function queueAfterEncode(MacroOutput $row): void
    {
        DB::afterCommit(fn () => $this->queueNow($row, true));
    }

    /**
     * Spec 320: ang bagong row ng import ng sheet: "waiting", at ang release job ay ilang segundo pagkatapos ng insert. Ang
     * phone ay hinuhusgahan sa padala, hindi sa insert. Ang ulit na import ng parehong row ay update, walang bagong job.
     */
    public function queueAfterImport(MacroOutput $row): void
    {
        DB::afterCommit(fn () => $this->queueNow($row, true, self::importWaitSeconds()));
    }

    /**
     * @param ?int $wait segundo bago ang release job ng waiting na row; null = ang backstop ng encode flow
     * @return bool true = naka-queue (may job; ang waiting ay ang backstop job)
     */
    public function queueNow(MacroOutput $row, bool $afterEncode = false, ?int $wait = null): bool
    {
        try {
            if (!self::configured() || !$row->exists || !self::fresh($row) || !$this->on((string) $row->PAGE) || !self::ready()) return false;
            $valid = $afterEncode || OrderPhone::website((string) $row->{'PHONE NUMBER'}) !== '';
            // Ang INSERT sa primary key ang bantay sa dobleng dispatch: ang row na may estado na ay walang ikalawang job.
            $made = DB::table(self::TABLE)->insertOrIgnore([
                'macro_output_id' => (int) $row->id,
                'state' => $afterEncode ? self::WAITING : ($valid ? self::QUEUED : self::INVALID_PHONE),
                'ts_date' => self::orderedAt($row->TIMESTAMP)?->toDateString(),
                'created_at' => $row->created_at,
                'updated_at' => now(),
            ]);
            if ($made !== 1 || !$valid) return false;
            if ($afterEncode) self::dispatch((int) $row->id, self::until($row->created_at), false, $wait ?? self::backstopSeconds());
            else self::dispatch((int) $row->id, self::until($row->created_at));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Spec 319: ang order na waiting ay ipapadala na (waiting → queued, saka ang job, parehong 6 oras mula sa pagkagawa ng row).
     * Ang kondisyonal na UPDATE ang bantay: isa lang ang nananalo sa resulta ng encode, sa backstop at sa sweep; ang iba ay
     * walang ginagawa. @return bool true = ito ang nagpadala
     */
    public function release(int $rowId): bool
    {
        try {
            if (!self::ready()) return false;
            $createdAt = DB::table(self::TABLE)->where('macro_output_id', $rowId)->where('state', self::WAITING)->value('created_at');
            if ($createdAt === null || !$this->write($rowId, ['state' => self::QUEUED], self::WAITING)) return false;
            self::dispatch($rowId, self::until(Carbon::parse($createdAt)));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Spec 319: tapos ang isang encode ng row (Runner, si Astra ng Encode order, Astra on the spot). Ang order ay ipinapadala
     * kapag final na ang resulta: hindi na naka-queue o tumatakbo ang encode at si Astra. Hindi kailanman nagpapabagsak ng encode.
     */
    public function encoded(OrderEncode $o): void
    {
        try {
            if (!$o->macro_output_id || $o->mode !== 'live') return;
            if (in_array(OrderVars::state($o), ['queued', 'running'], true)) return;
            // Astra on the spot (AddressQuestion) na naka-queue pa: ang RunSpotAstra ang tatawag ulit dito pagkatapos.
            if ((((array) ($o->input['astra'] ?? []))['status'] ?? null) === 'queued') return;
            $this->release((int) $o->macro_output_id);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Ang estado ng padala ng row, o null kapag walang padala. */
    public static function state(int $rowId): ?string
    {
        $s = DB::table(self::TABLE)->where('macro_output_id', $rowId)->value('state');

        return $s === null ? null : (string) $s;
    }

    /**
     * Ang padala ng job. @return array{result: string, reason: ?string} result: sent | skipped | failed | paused | retry
     */
    public function send(int $rowId, bool $probe = false): array
    {
        // Spec 368: the order goes out with the TeleSMS address and key of its page's company.
        if (\App\Support\Company::single()) return $this->sendNow($rowId, $probe);

        $co = OrderPages::companyOf($rowId, (string) MacroOutput::whereKey($rowId)->value('PAGE')); // spec 368c-5: its macro_output_pages row first
        // Spec 368c D9: a page with no company (two or more active) uses no company's key; Resend works once it is linked.
        if ($co === null) return self::state($rowId) === self::QUEUED ? $this->finish($rowId, self::NO_COMPANY) : ['result' => self::SKIPPED, 'reason' => 'not queued (' . self::state($rowId) . ')'];

        return \App\Support\Company::as($co, fn () => $this->sendNow($rowId, $probe));
    }

    private function sendNow(int $rowId, bool $probe): array
    {
        $state = self::state($rowId);
        if ($state !== self::QUEUED) return ['result' => self::SKIPPED, 'reason' => 'not queued (' . $state . ')'];
        $row = MacroOutput::query()->whereKey($rowId)->first(self::COLUMNS);
        if (!$row) return $this->finish($rowId, self::FAILED . ':row_gone');
        // Walang URL o key ngayon (hal. tinanggal sa env): naiiwang queued, makikita bilang stuck; walang tawag.
        if (!self::configured()) return ['result' => self::SKIPPED, 'reason' => 'not configured'];

        // Spec 321: an order the flow's Webhook step took is sent on a page whose switch is off too (its retry, the probe, Resend).
        if (!$this->on((string) $row->PAGE) && !\App\Services\Chatbot\WebhookSends::byStep($rowId)) return $this->finish($rowId, self::PAGE_OFF);
        if (mb_strtoupper(trim((string) $row->STATUS)) === 'CANNOT PROCEED') return $this->finish($rowId, self::CANNOT_PROCEED);
        $body = $this->payload($row);
        if ($body['customer_phone'] === '') return $this->finish($rowId, self::INVALID_PHONE);
        if ($body['customer_name'] === '') return $this->finish($rowId, self::NO_NAME);

        if (!$probe && Cache::has(self::pauseKey())) return $this->pause($rowId, 'paused');

        try {
            $res = Http::withToken((string) \App\Support\CompanyConfig::get('services.telesms.order_feed_key'))->acceptJson()->asJson()
                ->connectTimeout(5)->timeout(max(1, (int) config('telesms.order_feed.timeout', 10)))
                ->post(rtrim(trim((string) \App\Support\CompanyConfig::get('services.telesms.url')), '/') . self::PATH, $body);
        } catch (ConnectionException) {
            return ['result' => 'retry', 'reason' => 'TeleSMS did not answer'];
        } catch (Throwable $e) {
            report($e);

            return ['result' => 'retry', 'reason' => 'TeleSMS did not answer'];
        }

        $status = $res->status();
        $json = self::json($res->body());
        if ($res->successful()) {
            if (($json['status'] ?? null) === 'ignored') {
                $reason = is_string($json['reason'] ?? null) ? self::slug($json['reason']) : '';

                return ['code' => $status] + $this->finish($rowId, 'skipped:telesms_' . ($reason !== '' ? $reason : 'ignored'));
            }
            // Ang kontrata: accepted o duplicate lang ang naipadala. Ibang 2xx (hal. HTML na page ng maling URL) ay hindi
            // ipinagpapalagay na natawagan ang customer: failed na makikita at maipapadala ulit, walang retry.
            if (!in_array($json['status'] ?? null, ['accepted', 'duplicate'], true)) return ['code' => $status] + $this->finish($rowId, self::FAILED . ':' . $status . '_unexpected');
            $done = ['code' => $status] + $this->finish($rowId, self::SENT, ['sent_at' => now()]);
            Cache::forget(self::pauseKey());
            if (Cache::has(self::pausedRowsKey())) $this->resume();

            return $done;
        }
        if ($status === 401 || $status === 403) {
            Cache::put(self::pauseKey(), true, now()->addMinutes(self::pauseMinutes()));

            return ['code' => $status] + $this->pause($rowId, 'HTTP ' . $status);
        }
        // 404: ang daan sa TeleSMS ay wala pa (hal. hindi pa naka-deploy ang endpoint), hindi pagtanggi sa order: inuulit.
        if ($status === 404 || $status === 408 || $status === 429 || $status >= 500) return ['result' => 'retry', 'reason' => 'HTTP ' . $status, 'code' => $status];

        $state = self::FAILED . ':' . $status;
        if ($status === 422 && ($fields = self::fields($json))) $state .= ':' . implode(',', $fields);

        return ['code' => $status] + $this->finish($rowId, mb_substr($state, 0, self::STATE_LENGTH));
    }

    /**
     * Spec 321: the flow's Webhook step posts this order to TeleSMS now, in the step, through send(). The order is taken
     * with the same guard as every other path: the INSERT of a new state (queued), or the conditional UPDATE waiting →
     * queued (the step releases a spec 319 order at once; the backstop and the encode result then find nothing waiting).
     * An order that already has another state is never posted again here. The page switch is not read: the step's own
     * record (flow_webhook_sends) marks the order, so send() and its retry accept it on a page whose switch is off.
     * The go-live and the 24 h age still apply (fresh()). A "did not answer" goes to the normal job with the row's 6 h.
     * @return array{result: string, state: ?string, code?: ?int, reason?: ?string} result: not_set | not_new | already
     *         | sent | skipped | failed | paused | retry
     */
    public function sendFromStep(MacroOutput $row, ?int $flowId, string $nodeId): array
    {
        $id = (int) $row->id;
        if (!self::configured() || !self::ready() || !\App\Services\Chatbot\WebhookSends::ready()) return ['result' => 'not_set', 'state' => null];
        if (!self::fresh($row)) return ['result' => 'not_new', 'state' => self::state($id)];

        $made = DB::table(self::TABLE)->insertOrIgnore([
            'macro_output_id' => $id, 'state' => self::QUEUED, 'ts_date' => self::orderedAt($row->TIMESTAMP)?->toDateString(),
            'created_at' => $row->created_at, 'updated_at' => now(),
        ]) === 1;
        if (!$made && !$this->write($id, ['state' => self::QUEUED], self::WAITING)) return ['result' => 'already', 'state' => self::state($id)];

        \App\Services\Chatbot\WebhookSends::mark($id, \App\Services\Chatbot\WebhookDestinations::TELESMS, $flowId, $nodeId);
        $r = $this->send($id);
        if ($r['result'] === 'retry') {
            $createdAt = DB::table(self::TABLE)->where('macro_output_id', $id)->value('created_at');
            self::dispatch($id, self::until($createdAt ? Carbon::parse($createdAt) : null));
        }
        \App\Services\Chatbot\WebhookSends::finish($id, \App\Services\Chatbot\WebhookDestinations::TELESMS, $r['result'], $r['code'] ?? null,
            $r['result'] === self::SENT ? null : (string) ($r['reason'] ?? ''));

        return $r + ['state' => self::state($id)];
    }

    /** Lampas na sa oras ng retry (ang failed() ng job): gave_up, kapag queued pa. */
    public function gaveUp(int $rowId): void
    {
        try {
            $this->write($rowId, ['state' => self::GAVE_UP], self::QUEUED);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Ang "Resend" ng admin sa failed o gave_up na order: bagong job na may bagong 6 oras. Hindi na tinitingnan ang go-live at
     * ang 24 oras (sinadya ng admin, isang order), pero ang page, ang phone at ang CANNOT PROCEED ay tinitingnan pa ng job.
     * @return bool false kapag hindi na maipapadala (nabago ang estado, o walang URL/key)
     */
    public function again(int $rowId): bool
    {
        $state = self::state($rowId);
        if (!self::configured() || !self::resendable($state)) return false;
        if (!$this->write($rowId, ['state' => self::QUEUED], $state)) return false;
        self::dispatch($rowId, self::until(now()));

        return true;
    }

    /**
     * Ang "Resend" ng stuck (queued na hindi nagalaw nang lampas sa oras ng retry: nawala ang job, hal. walang worker). Ang
     * updated_at ng estado ay ginagawang ngayon (kaya hindi na ito stuck habang buhay ang bagong job), saka bagong job.
     * Ang dobleng job ay ligtas: ang ikalawa ay walang ginagawa kapag hindi na queued, at ang TeleSMS ay "duplicate".
     */
    public function redispatch(int $rowId): bool
    {
        if (!self::configured()) return false;
        // Spec 319: ang waiting na walang nag-release nang ganito katagal (patay pati ang scheduler): ipinapadala na, gaya ng backstop.
        $waiting = DB::table(self::TABLE)->where('macro_output_id', $rowId)->where('state', self::WAITING)->where('updated_at', '<', self::stuckBefore())->exists();
        if ($waiting) return $this->release($rowId);
        $n = DB::table(self::TABLE)->where('macro_output_id', $rowId)->where('state', self::QUEUED)->where('updated_at', '<', self::stuckBefore())
            ->update(['updated_at' => now()]);
        if ($n !== 1) return false;
        self::dispatch($rowId, self::until(now()));

        return true;
    }

    /**
     * Spec 320: telesms:orders-recheck-skipped. Ang skipped:invalid_phone na ang order ay bago pa (fresh(): go-live at edad),
     * naka-on ang page, at valid na ang phone ngayon, ay ibinabalik sa queued at ipinapadala gaya ng Resend (bagong oras ng
     * retry mula ngayon: ang sariling 6 oras ng row ay maaaring paubos na). Ang $hours ay ayon sa pagkagawa ng row. Ang ibang
     * estado ay hindi ginagalaw; ang UPDATE ay kondisyonal sa skipped:invalid_phone, kaya ang ikalawang takbo ay walang nagagawa.
     * @return array{found: int, valid: int, requeued: int, invalid: int, stale: int}
     */
    public function recheckSkipped(int $hours, bool $apply): array
    {
        $out = ['found' => 0, 'valid' => 0, 'requeued' => 0, 'invalid' => 0, 'stale' => 0];
        if (!self::ready()) return $out;
        $ids = DB::table(self::TABLE)->where('state', self::INVALID_PHONE)->where('created_at', '>=', now()->subHours(max(1, $hours)))
            ->orderBy('macro_output_id')->pluck('macro_output_id');
        foreach ($ids->chunk(500) as $chunk) {
            // Spec 368b: only the orders of the company it runs for.
            foreach (OrderPages::scope(MacroOutput::query(), 'PAGE')->whereKey($chunk->values()->all())->orderBy('id')->get(self::COLUMNS) as $row) {
                $out['found']++;
                if (!self::fresh($row) || !$this->on((string) $row->PAGE)) {
                    $out['stale']++;
                    continue;
                }
                if (OrderPhone::website((string) $row->{'PHONE NUMBER'}) === '') {
                    $out['invalid']++;
                    continue;
                }
                $out['valid']++;
                if (!$apply || !$this->write((int) $row->id, ['state' => self::QUEUED], self::INVALID_PHONE)) continue;
                self::dispatch((int) $row->id, self::until(now()));
                $out['requeued']++;
            }
        }

        return $out;
    }

    /** Ang naka-queue na hindi nagalaw mula noon ay stuck (lampas na sa oras ng retry ng anumang job nito). */
    public static function stuckBefore(): Carbon
    {
        return now()->subHours(self::retryHours() + 1);
    }

    public static function resendable(?string $state): bool
    {
        return $state === self::GAVE_UP || str_starts_with((string) $state, self::FAILED . ':');
    }

    /**
     * Ang bantay ng pause (telesms:orders-resume, kada 5 minuto): ang naka-pause na lampas na sa oras ng retry ay gave_up;
     * kapag lipas na ang pause, ang pinakaluma ay ipinapadala bilang probe (ang tinanggap ay nagpapadala ng mga iba).
     * @return array{probes: int, gave_up: int, released: int}
     */
    public function probe(): array
    {
        $out = ['probes' => 0, 'gave_up' => 0, 'released' => 0];
        if (!self::ready()) return $out;
        // Spec 319: ang waiting na lampas na sa backstop (nawala o hindi naipush ang backstop job, crash): ipinapadala na.
        $late = self::ofCompany(DB::table(self::TABLE)->where('state', self::WAITING)->where('updated_at', '<', now()->subSeconds(self::backstopSeconds() + self::SWEEP_GRACE_SECONDS)))
            ->orderBy('macro_output_id')->limit(self::resumeBatch())->pluck('macro_output_id');
        foreach ($late as $id) $out['released'] += $this->release((int) $id) ? 1 : 0;
        $out['gave_up'] = self::paused()->where('created_at', '<', now()->subHours(self::retryHours()))->update(['state' => self::GAVE_UP, 'updated_at' => now()]);
        if (!self::configured() || Cache::has(self::pauseKey())) return $out;
        $first = self::paused()->orderBy('macro_output_id')->first(['macro_output_id', 'created_at']);
        if ($first && $this->requeue((int) $first->macro_output_id, $first->created_at, true)) $out['probes']++;

        return $out;
    }

    /** Ang body ayon sa kontrata (putol sa mga haba nito). */
    public function payload(MacroOutput $row): array
    {
        $name = self::cut((string) $row->{'FULL NAME'}, 120);
        if (trim($name) === '') $name = self::cut((string) $row->fb_name, 120);
        $at = self::orderedAt($row->TIMESTAMP) ?? ($row->created_at ? $row->created_at->copy() : now());

        $body = [
            'external_id' => ForbeastOrders::ref((int) $row->id, (string) $row->PAGE),
            'source' => self::source(OrderPages::companyOf((int) $row->id, (string) $row->PAGE)),
            'shop_name' => self::cut(trim((string) $row->PAGE), 120),
            'customer_name' => trim($name),
            'customer_phone' => OrderPhone::website((string) $row->{'PHONE NUMBER'}),
        ];
        $item = trim(self::cut(trim((string) $row->ITEM_NAME), 255));
        if ($item !== '') $body['item'] = $item;
        $cod = self::amount((string) $row->COD);
        if ($cod !== null) $body['cod_amount'] = $cod;
        foreach (self::PLACES as $field => [$column, $length]) {
            $place = self::clean((string) $row->{$column}, $length);
            if ($place !== '') $body[$field] = $place;
        }
        $shop = trim((string) $row->{'SHOP DETAILS'}) !== '' ? (string) $row->{'SHOP DETAILS'} : (string) $row->shop_details;
        $details = self::details($shop);
        if ($details) $body['details'] = $details;
        $body['ordered_at'] = $at->setTimezone('Asia/Manila')->format('Y-m-d\TH:i:sP');

        return $body;
    }

    /**
     * Spec 316: ang details mula sa mga linyang "LABEL: value" ng $shop, ang mga label sa $labels lang (hindi pinapansin ang
     * laki ng titik), sa ayos ng $labels. Ang key ay ang label sa mga character ng kontrata ([A-Za-z0-9 _.-], ang iba ay
     * espasyo, hanggang 40); ang value ay valid na UTF-8, trim, hanggang 500. Ang blangko ay wala (walang null); ang unang
     * linya ang masusunod sa parehong label; hanggang 40.
     * @param array<int, string> $labels
     * @return array<string, string>
     */
    public static function details(string $shop, array $labels = self::DETAIL_LINES): array
    {
        $want = [];
        foreach ($labels as $label) $want[mb_strtoupper(trim($label), 'UTF-8')] ??= $label;
        $found = [];
        foreach (preg_split('/\R/u', self::clean($shop, PHP_INT_MAX)) ?: [] as $line) {
            if (!preg_match('/^\s*([^:]+?)\s*:(.*)$/u', $line, $m)) continue;
            $label = mb_strtoupper($m[1], 'UTF-8');
            if (!isset($want[$label]) || isset($found[$label])) continue;
            $value = self::clean($m[2], self::DETAIL_VALUE_LENGTH);
            if ($value !== '') $found[$label] = $value;
        }

        $out = [];
        foreach ($want as $label => $original) {
            if (!isset($found[$label]) || count($out) >= self::DETAILS_MAX) continue;
            // Pagkatapos palitan ang ibang character, ASCII na lang ang key: substr ay ligtas.
            $key = trim((string) preg_replace('/ {2,}/', ' ', (string) preg_replace('/[^A-Za-z0-9 _.-]+/', ' ', $original)));
            $key = rtrim(substr($key, 0, self::DETAIL_KEY_LENGTH));
            if ($key !== '' && !isset($out[$key])) $out[$key] = $found[$label];
        }

        return $out;
    }

    /** Valid na UTF-8, trim, hanggang $length na character, trim ulit (ang putol ay hindi nag-iiwan ng espasyo sa dulo). */
    private static function clean(string $value, int $length): string
    {
        return trim(self::cut(trim($value), $length));
    }

    /** Ang source ng kontrata (likha o incepxion): ang site ng ref kapag isa sa dalawa, kung hindi ay ang company ($co). */
    public static function source(?string $co = null): string
    {
        $site = ForbeastOrders::site($co);

        return ForbeastSite::known($site) ? $site : ForbeastSite::self($co);
    }

    /** Ang mga bilang kada araw ng order (ts_date) at estado, sa huling $days na araw. @return array<string, array<string, int>> */
    public static function stats(int $days = 14): array
    {
        $rows = DB::table(self::TABLE)->where('ts_date', '>=', now()->subDays(max(1, $days) - 1)->toDateString())
            // Spec 368c (#18): the sends of the user's company's orders, as problems() (one company on the server: no extra SQL).
            ->when(!\App\Support\Company::single(), fn ($q) => $q->whereIn('macro_output_id', OrderPages::scope(DB::table('macro_output')->select('id'), 'PAGE')))
            ->groupBy('ts_date', 'state')->orderByDesc('ts_date')->get(['ts_date', 'state', DB::raw('COUNT(*) as n')]);
        $out = [];
        foreach ($rows as $r) {
            $day = substr((string) $r->ts_date, 0, 10);
            $out[$day][(string) $r->state] = ($out[$day][(string) $r->state] ?? 0) + (int) $r->n;
        }

        return $out;
    }

    /**
     * Ang failed, gave_up at stuck na padala sa huling $days na araw, pinakabago muna, kasama ang mga detalye ng order (sa
     * primary key ng macro_output lang). @return array<int, array{id: int, state: string, stuck: bool, page: string, name: string, ordered: string}>
     */
    public static function problems(int $days, int $limit = 200): array
    {
        $rows = DB::table(self::TABLE)->where('ts_date', '>=', now()->subDays(max(1, $days) - 1)->toDateString())
            ->where(fn ($q) => $q->where('state', 'like', self::FAILED . ':%')->orWhere('state', self::GAVE_UP)
                ->orWhere(fn ($s) => $s->whereIn('state', [self::QUEUED, self::WAITING])->where('updated_at', '<', self::stuckBefore())))
            // Spec 368b: the sends of the user's company's orders (one company on the server: no extra SQL).
            ->when(!\App\Support\Company::single(), fn ($q) => $q->whereIn('macro_output_id', OrderPages::scope(DB::table('macro_output')->select('id'), 'PAGE')))
            ->orderByDesc('macro_output_id')->limit($limit)->get(['macro_output_id', 'state']);
        $orders = MacroOutput::query()->whereKey($rows->pluck('macro_output_id')->all())->get(['id', 'PAGE', 'FULL NAME', 'fb_name', 'TIMESTAMP'])->keyBy('id');

        return $rows->map(function ($r) use ($orders) {
            $o = $orders[(int) $r->macro_output_id] ?? null;

            return [
                'id' => (int) $r->macro_output_id, 'state' => (string) $r->state, 'stuck' => in_array($r->state, [self::QUEUED, self::WAITING], true),
                'page' => (string) $o?->PAGE, 'name' => trim((string) $o?->{'FULL NAME'}) !== '' ? (string) $o->{'FULL NAME'} : (string) $o?->fb_name,
                'ordered' => (string) $o?->TIMESTAMP,
            ];
        })->all();
    }

    private static function until(?Carbon $from): int
    {
        return ($from ? $from->copy() : now())->addHours(self::retryHours())->getTimestamp();
    }

    /** The paused sends of the current company's orders (spec 368c-5; one company: every paused send, as before). */
    private static function paused(): Builder
    {
        return self::ofCompany(DB::table(self::TABLE)->where('state', self::PAUSED));
    }

    /** Keeps rows of this table to the current company's orders when two or more companies are active; one company: no SQL. */
    private static function ofCompany(Builder $q): Builder
    {
        return $q->when(!\App\Support\Company::single(), fn ($s) => $s->whereIn('macro_output_id', OrderPages::scope(DB::table('macro_output')->select('id'), 'PAGE')));
    }

    /** The pause flag of the current company (the TeleSMS key that was refused is that company's). */
    public static function pauseKey(): string
    {
        return self::PAUSE_KEY . \App\Support\Company::cacheSuffix();
    }

    /** "Some sends of the current company are paused." */
    public static function pausedRowsKey(): string
    {
        return self::PAUSED_ROWS_KEY . \App\Support\Company::cacheSuffix();
    }

    /**
     * Tinanggap na ang key: isang batch ng naka-pause ay naka-queue ulit (parehong 6 oras mula sa pagkagawa ng row). Ang
     * tanda ay inaalis lang kapag wala nang naka-pause, kaya ang susunod na tinanggap ay nagpapatuloy hanggang maubos.
     */
    private function resume(): void
    {
        $batch = self::paused()->orderBy('macro_output_id')->limit(self::resumeBatch())->get(['macro_output_id', 'created_at']);
        foreach ($batch as $r) $this->requeue((int) $r->macro_output_id, $r->created_at, false);
        if (!self::paused()->exists()) Cache::forget(self::pausedRowsKey());
    }

    private function requeue(int $rowId, $createdAt, bool $probe): bool
    {
        if (!$this->write($rowId, ['state' => self::QUEUED], self::PAUSED)) return false;
        self::dispatch($rowId, self::until($createdAt ? Carbon::parse($createdAt) : null), $probe);

        return true;
    }

    /** @return array{result: string, reason: ?string} */
    private function finish(int $rowId, string $state, array $extra = []): array
    {
        $this->write($rowId, ['state' => $state] + $extra, self::QUEUED);
        $result = $state === self::SENT ? self::SENT : (str_starts_with($state, self::FAILED) ? self::FAILED : self::SKIPPED);

        return ['result' => $result, 'reason' => $state];
    }

    /** @return array{result: string, reason: ?string} */
    private function pause(int $rowId, string $why): array
    {
        $this->write($rowId, ['state' => self::PAUSED], self::QUEUED);
        Cache::forever(self::pausedRowsKey(), true);

        return ['result' => self::PAUSED, 'reason' => $why];
    }

    /** Kondisyonal na UPDATE: walang sulat kapag iba na ang estado (hal. may ibang job na nauna). */
    private function write(int $rowId, array $values, string $from): bool
    {
        return DB::table(self::TABLE)->where('macro_output_id', $rowId)->where('state', $from)->update($values + ['updated_at' => now()]) === 1;
    }

    /**
     * Ang job, pagkatapos ng commit; ang pumalyang push ay hindi nagpapabagsak ng order (naiiwang queued, makikita bilang stuck).
     * $backstop: segundo bago ang backstop job ng waiting na order (spec 319); null = ang padala mismo, ngayon.
     */
    private static function dispatch(int $rowId, int $until, bool $probe = false, ?int $backstop = null): void
    {
        DB::afterCommit(function () use ($rowId, $until, $probe, $backstop) {
            try {
                if ($backstop !== null) SendOrderToTelesms::dispatch($rowId, $until, false, true)->delay(now()->addSeconds($backstop));
                else SendOrderToTelesms::dispatch($rowId, $until, $probe);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** Ang COD bilang numero (>= 0, hanggang 2 decimal), walang kuwit, ₱ at espasyo; null kapag hindi numero. */
    private static function amount(string $raw): int|float|null
    {
        $p = str_replace([',', '₱', ' ', "\u{00A0}"], '', trim($raw));
        if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $p)) return null;

        return str_contains($p, '.') ? (float) $p : (int) $p;
    }

    private static function json(string $body): array
    {
        $j = json_decode($body, true);

        return is_array($j) ? $j : [];
    }

    /** Ang mga pangalan ng field na mali ayon sa 422 ("errors" o "fields", object o listahan), nililinis, hanggang 8. */
    private static function fields(array $json): array
    {
        $raw = is_array($json['errors'] ?? null) ? $json['errors'] : (is_array($json['fields'] ?? null) ? $json['fields'] : []);
        $names = array_is_list($raw) ? $raw : array_keys($raw);
        $clean = [];
        foreach ($names as $n) {
            if (!is_string($n)) continue;
            $n = (string) preg_replace('/[^a-z0-9_.]/', '', strtolower($n));
            if ($n !== '' && !in_array($n, $clean, true)) $clean[] = mb_substr($n, 0, 40);
        }

        return array_slice($clean, 0, 8);
    }

    private static function slug(string $text): string
    {
        return mb_substr((string) preg_replace('/[^a-z0-9_]/', '', strtolower(str_replace([' ', '-'], '_', trim($text)))), 0, 40);
    }

    /** Valid na UTF-8 at hanggang $length na character. */
    private static function cut(string $value, int $length): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) $value = (string) mb_scrub($value, 'UTF-8');

        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }
}
