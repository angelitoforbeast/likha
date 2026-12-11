<?php

namespace App\Services;

use App\Jobs\SendChatblastMessage;
use App\Services\Chatbot\BotcakeSendQueue;
use App\Services\Chatbot\CustomerReach;
use App\Models\AppSetting;
use App\Models\BotcakeMessage;
use App\Models\ChatblastCampaign;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ang pagpapadala ng /chatblast, isang mensahe kada job sa queue na "chatblast" (hindi sa default, na hawak ng Botcake
 * sync nang ilang oras). Ang sunod-sunod na napatunayan: (1) isulat ang custom field (field.message) ng customer,
 * (2) basahin ulit at dapat eksaktong pareho ang text, kung hindi ay field_mismatch at walang padala, (3) i-send ang
 * flow (flow.shipping). Ang bawat hakbang ay itinatala sa row (request na walang token, HTTP, sagot).
 * Ang naipadala ay hindi na mapapadala ulit: queue() ay tumatanggap lang ng hindi pa naipapadala, at may isang totoong
 * row lang kada waybill at uri (dedupe_key). Kapag hindi tiyak kung natanggap ng Botcake ang send_flow (5xx, walang
 * sagot, o naputol ang job pagkatawag nito), "unknown" ang row: hindi ito kinukuha ng anumang Send o Retry.
 */
class ChatblastSender
{
    /** Ang mga status na maaaring ipadala (o ipadala ulit). */
    public const SENDABLE = ['ready', 'failed', 'field_mismatch', 'skipped'];
    public const QUEUE = 'chatblast';
    public const HIGH_QUEUE = 'chatblast-high'; // nauuna: ang Delivering (ngayong araw lang ito darating sa customer)
    public const HIGH_KIND = 'delivering';
    public const OFF = 'The sequence is off';
    public const NO_CAMPAIGN = 'This message has no sequence';
    private const PAUSED = 'chatblast.paused';
    private const BODY_MAX = 1500;

    /**
     * send_flow calls in one run when Botcake refuses with pages_utility_messaging (spec 359): a row of the reserved page
     * "_all", provider botcake. The refusal comes and goes per call, and success:false means nothing was sent.
     */
    public const UTILITY_TRIES_KEY = 'chatblast.utility_tries';
    public const UTILITY_TRIES_DEFAULT = 3;
    public const UTILITY_TRIES_MIN = 1;
    public const UTILITY_TRIES_MAX = 5;
    public const UTILITY_REFUSAL = 'pages_utility_messaging';

    public function __construct(private PageSettings $settings, private BotcakeCustomerSync $sync, private Chatblast $chatblast)
    {
    }

    /**
     * Ilagay sa queue ang mga row na maaaring ipadala (hindi ang sa naka-off na campaign). Spec 368b: only rows of the
     * current company's pages (another company's id is left alone; no clause with one company). @return int bilang na naka-queue
     */
    public function queue(array $ids, ?int $userId): int
    {
        $queued = 0;
        $off = ChatblastCampaign::where('active', false)->pluck('kind')->all();
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            $ok = Company::scope(BotcakeMessage::whereKey($id), 'page_name')->whereIn('status', self::SENDABLE)->whereNotNull('psid')->whereNotIn('kind', $off)
                ->update(['status' => 'queued', 'queued_at' => now(), 'sent_by' => $userId, 'reason' => null]);
            if ($ok) {
                SendChatblastMessage::dispatch($id);
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * "Send test": ang text ng row ay ipinapadala sa test PSID ng page (botcake.test_psid), bilang bagong row na test.
     * Hindi nito hinaharangan ang totoong padala (walang dedupe_key). Null kapag walang test PSID ang page.
     */
    public function sendTest(int $id, ?int $userId): ?BotcakeMessage
    {
        $row  = BotcakeMessage::findOrFail($id);
        Company::ensurePage($row->page_name); // spec 368b: another company's row is not found
        $psid = trim((string) $this->settings->get($row->page_name, 'botcake', 'test_psid'));
        if ($psid === '') return null;

        $test = BotcakeMessage::create([
            'page_name' => $row->page_name, 'macro_output_id' => $row->macro_output_id, 'waybill' => $row->waybill,
            'kind' => $row->kind, 'fb_name' => $row->fb_name, 'psid' => $psid, 'vars' => $row->vars, 'text' => $row->text,
            'jnt_status' => $row->jnt_status, 'status' => 'queued', 'is_test' => true, 'test_of' => $row->id,
            'queued_at' => now(), 'created_by' => $userId, 'sent_by' => $userId,
        ]);
        SendChatblastMessage::dispatch($test->id);

        return $test->fresh();
    }

    /**
     * Send test ng page settings para sa page na wala pang mensahe: isang maikling text sa Test PSID ng page. Null kapag
     * walang Test PSID.
     */
    public function sendTestText(string $page, string $text, ?int $userId): ?BotcakeMessage
    {
        $psid = trim((string) $this->settings->get($page, 'botcake', 'test_psid'));
        if ($psid === '') return null;

        $test = BotcakeMessage::create([
            'page_name' => $this->settings->normPage($page), 'waybill' => 'TEST', 'kind' => 'test', 'psid' => $psid, 'text' => $text,
            'status' => 'queued', 'is_test' => true, 'queued_at' => now(), 'created_by' => $userId, 'sent_by' => $userId,
        ]);
        SendChatblastMessage::dispatch($test->id);

        return $test->fresh();
    }

    /** The send_flow calls per run on the pages_utility_messaging refusal: the _all row, or 3 when it is missing or not 1 to 5. */
    public function utilityTries(): int
    {
        $v = trim((string) $this->settings->get(\App\Support\Company::allPage(), 'botcake', self::UTILITY_TRIES_KEY));

        return self::validTries($v) ?? self::UTILITY_TRIES_DEFAULT;
    }

    /** A whole number from 1 to 5 (digits only), or null. */
    public static function validTries(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) return null;
        $v = trim((string) $value);
        if (!preg_match('/^\d{1,2}$/', $v)) return null;

        return (int) $v >= self::UTILITY_TRIES_MIN && (int) $v <= self::UTILITY_TRIES_MAX ? (int) $v : null;
    }

    public function paused(): bool
    {
        return AppSetting::get(self::PAUSED) === '1';
    }

    /** Pause: ang mga naka-queue ay naghihintay; ang job na tumatakbo na ay tinatapos ang mensahe nito. */
    public function pause(): void
    {
        AppSetting::set(self::PAUSED, '1');
    }

    /** Resume: isang job ulit para sa bawat naka-queue (ang dobleng job ay walang ginagawa: kinukuha muna ang row). */
    public function resume(): int
    {
        AppSetting::set(self::PAUSED, '0');

        $n = 0;
        // Spec 368c #16: the pause is per company (CompanySetting), so Resume sends the company's own queued rows.
        Company::scope(BotcakeMessage::where('status', 'queued'), 'page_name')->select('id')->chunkById(500, function ($rows) use (&$n) {
            foreach ($rows as $row) {
                SendChatblastMessage::dispatch($row->id);
                $n++;
            }
        });

        return $n;
    }

    /** Ang trabaho ng isang job: ipadala ang isang mensahe. */
    public function process(int $id): void
    {
        if ($this->paused()) return; // naiiwang queued; ang Resume ang magpapadala ulit

        // Kunin ang row: isang job lang ang nagpapadala nito, kahit naulit ang job.
        $claimed = BotcakeMessage::whereKey($id)->where('status', 'queued')
            ->update(['status' => 'sending', 'attempts' => DB::raw('attempts + 1')]);
        if (!$claimed) return;

        $m = BotcakeMessage::findOrFail($id);
        try {
            $this->deliver($m);
        } catch (Throwable $e) {
            report($e);
            $steps = (array) ($m->fresh()->steps ?? []);
            [$status, $why] = $this->flowCalled($steps) ? ['unknown', self::UNSURE] : ['failed', 'Error'];
            $this->finish($m, $status, $why . ': ' . mb_substr($e->getMessage(), 0, 200), null, $steps);
        }
    }

    private const UNSURE = 'Not sure it was sent (send_flow was called)';
    /** Spec 368c D9/D6: the reason on a row whose page has no company (two or more active) or an inactive one. */
    public const NO_COMPANY = 'The page has no active company on this site; not sent';

    /**
     * Ang lock ng isang customer (page + PSID). Iisang custom field at flow ang gamit ng lahat ng mensahe ng page, kaya
     * isang mensahe lang sabay sa isang customer: mula sa pagsulat ng field hanggang ilang segundo pagkatapos ng flow.
     */
    public static function customerLockKey(string $page, string $psid): string
    {
        return 'chatblast-customer:' . sha1(mb_strtolower(preg_replace('/\s+/u', ' ', trim($page)), 'UTF-8') . '|' . trim($psid));
    }

    /** Hindi pa puwede ngayon (may hawak ang ibang job o nasa gap pa): balik sa queue, subok ulit pagkatapos ng gap. */
    private function later(BotcakeMessage $m): void
    {
        BotcakeMessage::whereKey($m->id)->where('status', 'sending')->update(['status' => 'queued', 'attempts' => DB::raw('CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END')]);
        SendChatblastMessage::dispatch($m->id)->delay(now()->addSeconds($this->gap() + 1));
    }

    public function gap(): int
    {
        return max(0, (int) config('services.botcake.chatblast_customer_gap', 20));
    }

    /** Pinatay ang job (hal. timeout) habang nagpapadala. Ang mga hakbang ay naitala na habang nangyayari. */
    public function killed(int $id): void
    {
        $m = BotcakeMessage::whereKey($id)->where('status', 'sending')->first();
        if (!$m) return;
        if (BotcakeSendQueue::holds($id)) return; // nasa botcake:send-pool na: ang pool ang magtatapos

        $unsure = $this->flowCalled((array) ($m->steps ?? []));
        BotcakeMessage::whereKey($id)->where('status', 'sending')->update($unsure
            ? ['status' => 'unknown', 'reason' => self::UNSURE . '; the job was killed. Check Botcake before sending again']
            : ['status' => 'failed', 'reason' => 'The job was killed before send_flow was called (e.g. a timeout); safe to send again']);
    }

    private function flowCalled(array $steps): bool
    {
        return in_array('flow', array_column($steps, 'step'), true);
    }

    private function deliver(BotcakeMessage $m): void
    {
        // Spec 368b: a row is sent as its page's company (its campaign, settings and keys), whoever queued it. One company:
        // always the same company, nothing changes.
        $co = \App\Services\Chatbot\PageCompany::of($m->page_name);
        if ($co === null) {
            // Spec 368c D9/D6 (PageCompany): a page with no company, or of an inactive company, is never sent from.
            $this->finish($m, 'no_config', self::NO_COMPANY, null, []);

            return;
        }
        if ($co !== Company::current()) {
            Company::as($co, fn () => $this->deliver($m));

            return;
        }
        $cfg = [];
        foreach (Chatblast::REQUIRED as $key) $cfg[$key] = trim((string) $this->settings->get($m->page_name, 'botcake', $key));
        $missing = array_keys(array_filter($cfg, fn ($v) => $v === ''));
        if ($missing) {
            $this->finish($m, 'no_config', 'missing ' . implode(', ', $missing), null, []);
            return;
        }
        // A broadcast row (spec 263): its own checks (stopped, paused, the page paused or not Ready) instead of the
        // sequence, waybill and daily-cap checks below; the token, the customer lock and gap, CustomerReach and the three
        // steps are the same.
        $broadcast = $m->kind === Broadcast::KIND;
        if ($broadcast && !$this->broadcastMaySend($m)) return;
        // Ang page ay dapat Ready: may kumpirmadong padala (test o totoo) pagkatapos ng huling pagbabago ng setup. Ang test
        // send mismo ang paraan para maging Ready, kaya hindi ito saklaw. Babalik sa ready sa unang pagkuha pagkatapos ng test.
        // Ang dahilan ay ang X ng setup check o ng delivered check kapag mayroon, kung hindi "needs a test send".
        if (!$m->is_test && !$broadcast && ($why = app(ChatblastReady::class)->reason($m->page_name)) !== null) {
            $this->finish($m, 'no_config', $why, null, []);
            return;
        }

        // Ang campaign ay dapat naka-on, ang waybill ay nasa mga status pa nito (hal. hindi na "In Transit" kapag
        // Delivered na), isa lang kada araw ang mensahe ng campaign sa waybill, at dapat mayroon pa ang araw nito.
        if (!$m->is_test && !$broadcast) {
            $c = $this->chatblast->campaign($m->kind);
            if (!$c) { // walang campaign (hal. inalis): hindi ipinapadala nang walang patakaran
                $this->finish($m, 'skipped', self::NO_CAMPAIGN, null, []);
                return;
            }
            if (!$c->active) {
                $this->finish($m, 'skipped', self::OFF, null, []);
                // Ang pag-on ulit ay gagawa ng bagong row para sa waybill (hindi naiipit sa key ng nilaktawan).
                BotcakeMessage::whereKey($m->id)->update(['dedupe_key' => null]);
                return;
            }
            if (!$this->chatblast->onPage($c, $m->page_name)) {
                $this->finish($m, 'skipped', Chatblast::pageReason($m->page_name), null, []);
                // Maaaring ibalik ang page sa campaign: ang susunod na kuha ay gagawa ng bagong row.
                BotcakeMessage::whereKey($m->id)->update(['dedupe_key' => null]);
                return;
            }
            // Requires On Delivery: kapag luma na (o wala) ang rider data, i-track ulit ang waybill (status at rider) at
            // buuin ulit ang text.
            if ($c->requires_on_delivery) {
                $stop = $this->chatblast->refreshRider($m);
                $m->refresh();
                if ($stop !== null) {
                    $this->finish($m, $stop[0], $stop[1], null, []);
                    // Pansamantala ang bigong subok: ang susunod na On Delivery (hal. kinabukasan) ay may sariling row.
                    if ($stop[0] === 'skipped') BotcakeMessage::whereKey($m->id)->update(['dedupe_key' => null]);
                    return;
                }
            }
            $why = $this->chatblast->staleFor($c, $m->waybill, $m->page_name) ?? $this->chatblast->blockedToday($m);
            if ($why !== null) {
                $this->finish($m, 'skipped', $why, null, []);
                return;
            }

        }

        // Walang blangko o kulang na text: "Hello Ma'am/Sir , …" o may {placeholder} pang hindi napalitan.
        if (trim((string) $m->text) === '') {
            $this->finish($m, 'no_config', 'incomplete text: empty', null, []);
            return;
        }
        if (preg_match('/\{(' . implode('|', Chatblast::PLACEHOLDERS) . ')\}/', (string) $m->text, $left)) {
            $this->finish($m, 'no_config', 'incomplete text: ' . $left[0] . ' is still in it', null, []);
            return;
        }

        // Sa kasalukuyang PSID at page lang ng order: kapag naitama ang tugma, hindi ang dating tao ang tatanggap.
        if (!$m->is_test && $m->macro_output_id) {
            $order = DB::table('macro_output')->where('id', $m->macro_output_id)->first(['botcake_psid', 'PAGE']);
            $samePsid = $order && trim((string) $order->botcake_psid) !== '' && trim((string) $order->botcake_psid) === (string) $m->psid;
            $samePage = $order && trim((string) $order->PAGE) !== '' && $this->settings->pageKey((string) $order->PAGE) === $this->settings->pageKey($m->page_name);
            if (!$samePsid || !$samePage) {
                $this->finish($m, 'skipped', 'the PSID/page changed', null, []);
                BotcakeMessage::whereKey($m->id)->update(['dedupe_key' => null]); // ang susunod na kuha ay gagawa ng bagong row
                return;
            }
        }

        $cap = max(1, (int) config('services.botcake.chatblast_daily_cap', 3000));
        if (!$m->is_test && !$broadcast) {
            // Kasama ang unknown: maaaring naipadala na. Dalawang bilang, bawat isa sa sariling index (walang OR).
            // A broadcast has its own hourly cap per page and does not use up the waybill updates' daily cap.
            $start = Carbon::now('Asia/Manila')->startOfDay();
            $count = fn (string $status, string $column) => BotcakeMessage::where('page_name', $m->page_name)->where('status', $status)
                ->where($column, '>=', $start)->where('is_test', false)->where('kind', '<>', Broadcast::KIND)->count();
            $today = $count('sent', 'sent_at') + $count('unknown', 'updated_at');
            if ($today >= $cap) {
                $this->finish($m, 'skipped', 'Page daily cap reached (' . $cap . ' today); send again tomorrow', null, []);
                return;
            }
            // Ang cap ng campaign sa page (kung mayroon): ang sa campaign na ito lang ang bilang; hindi nito tinataasan ang
            // cap ng page sa itaas.
            if (($own = (int) ($c->daily_cap ?? 0)) > 0) {
                $mine = fn (string $status, string $column) => BotcakeMessage::where('page_name', $m->page_name)->where('kind', $m->kind)
                    ->where('status', $status)->where($column, '>=', $start)->where('is_test', false)->count();
                if ($mine('sent', 'sent_at') + $mine('unknown', 'updated_at') >= $own) {
                    $this->finish($m, 'skipped', Chatblast::CAMPAIGN_CAP . ' (' . $own . ' today); send again tomorrow', null, []);
                    // Para sa araw na ito lang: bukas ay may sariling row ulit ang waybill.
                    BotcakeMessage::whereKey($m->id)->update(['dedupe_key' => null]);
                    return;
                }
            }
        }

        // Invalid na ang token (hal. 401 sa naunang mensahe): hindi na tinatawagan ang Botcake hangga't hindi naaayos.
        if (str_starts_with((string) $this->settings->get($m->page_name, 'botcake', 'token_status'), 'invalid')) {
            $this->finish($m, 'failed', 'Token invalid: fix it on /page-settings (Test token) before sending', null, []);
            return;
        }

        $key  = self::customerLockKey($m->page_name, (string) $m->psid);
        $lock = Cache::lock($key, 300); // mas mahaba sa pinakamatagal na mensahe (~270 s)
        if (!$lock->get()) {
            $this->later($m);
            return;
        }
        try {
            if (Cache::has($key . ':gap')) {
                $this->later($m);
                return;
            }
            // Sa loob ng lock ng customer: ang ibang campaign ng parehong waybill ay tapos na (sent o unknown) o hindi
            // pa nagsisimula, kaya ang naipadala lang talaga ang humaharang (hindi ang naka-queue na maaaring mabigo).
            // Itala ang status na kasalukuyan (hindi ang noong binuo): ito ang status na ipapadalhan ng mensahe, at
            // ito ang tinitingnan ng ibang campaign sa patakarang isa kada araw kada status.
            if (!$m->is_test && !$broadcast && ($status = $this->chatblast->currentStatus($m->waybill)) !== null && $status !== $m->jnt_status) {
                $m->forceFill(['jnt_status' => $status])->save();
            }
            if (!$m->is_test && !$broadcast && ($why = $this->chatblast->sentByOtherCampaign($m)) !== null) {
                $this->finish($m, 'skipped', $why, null, []);
                // Para sa araw na ito lang: bukas ay may sariling row ulit ang waybill sa campaign na ito.
                BotcakeMessage::whereKey($m->id)->update(['dedupe_key' => null]);
                return;
            }
            // Sinabi ng Meta na hindi maabot ang customer (#551, #10 ng window): walang padala hanggang sumulat siya. Naiiwan
            // ang dedupe_key: ang bagong row sa bawat kuha ay lalaktawan lang din.
            if (!$m->is_test && ($why = $this->unreachable($m)) !== null) {
                $this->finish($m, 'skipped', $why, null, []);
                return;
            }
            // Sa botcake:send-pool (kapag buhay): doon ang tatlong hakbang. Ang lock ay binibitawan na ngayon (walang hawak habang
            // naghihintay sa pila); kukunin ulit ng pool kapag sinimulan ang mensahe (poolStart). Bakante agad ang worker.
            if (BotcakeSendQueue::submitChatblast($m, $cfg, $key)) return;
            try {
                $this->sendSteps($m, $cfg);
            } finally {
                Cache::put($key . ':gap', 1, $this->gap()); // ilang segundo pa bago ang susunod na mensahe sa customer
            }
        } finally {
            $lock->release();
        }
    }

    /** Ang lock ng customer na kinukuha ng pool: ang tatlong hakbang, kasama ang ulit ng sulat at basa (15 s, saka 60 s). */
    public const POOL_LOCK_SECONDS = 900;

    /**
     * Sinisimulan ng pool ang mensahe (hindi noong pumila): ang lock ng customer, ang gap, at ang ibang campaign ng waybill na
     * naipadala habang naghihintay ito. @return string|null ang may-ari ng lock (ituloy), null kapag hindi pa ngayon (may
     * hawak o nasa gap pa), o '' kapag tapos na ang mensahe nang walang padala (nilaktawan).
     */
    public function poolStart(BotcakeMessage $m, string $key): ?string
    {
        $lock = Cache::lock($key, self::POOL_LOCK_SECONDS);
        if (!$lock->get()) return null;
        if (Cache::has($key . ':gap')) {
            $lock->release();
            return null;
        }
        // A broadcast row that waited in the pool: stopped or paused meanwhile → no send (cancelled, or back to queued).
        $broadcast = $m->kind === Broadcast::KIND;
        if ($broadcast && !$this->broadcastMaySend($m)) {
            $lock->release();
            return '';
        }
        if (!$m->is_test && !$broadcast && ($why = $this->chatblast->sentByOtherCampaign($m)) !== null) {
            $this->finish($m, 'skipped', $why, null, []);
            BotcakeMessage::whereKey($m->id)->update(['dedupe_key' => null]); // gaya ng sa job: bukas ay may sariling row ulit
            $lock->release();
            return '';
        }
        // Naging hindi maabot ang customer habang nasa pila ang mensahe (gaya ng sa job: walang padala, naiiwan ang dedupe_key).
        if (!$m->is_test && ($why = $this->unreachable($m)) !== null) {
            $this->finish($m, 'skipped', $why, null, []);
            $lock->release();
            return '';
        }

        return (string) $lock->owner();
    }

    /**
     * A broadcast row may be sent now (Broadcast::hold): true = go on. Otherwise the row is finished without a send
     * (stopped → cancelled; gone → skipped) or, when the broadcast or its page is paused, put back to queued with the
     * reason; Resume dispatches it again. A row without a flow id is never sent with another flow.
     */
    private function broadcastMaySend(BotcakeMessage $m): bool
    {
        if (Broadcast::flowId($m) <= 0) {
            $this->finish($m, 'no_config', 'The broadcast row has no flow', null, []);
            return false;
        }
        $hold = app(Broadcast::class)->hold($m);
        if ($hold === null) return true;
        if ($hold[0] === 'wait') {
            BotcakeMessage::whereKey($m->id)->where('status', 'sending')
                ->update(['status' => 'queued', 'reason' => mb_substr('Waiting: ' . $hold[1], 0, 255), 'attempts' => DB::raw('CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END')]);
            return false;
        }
        $this->finish($m, $hold[0], $hold[1], null, []);

        return false;
    }

    /** Ang dahilan ng laktaw kapag hindi maabot ang customer sa page (CustomerReach), o null. */
    private function unreachable(BotcakeMessage $m): ?string
    {
        return CustomerReach::skipReason($this->pageId($m), (string) $m->psid);
    }

    /** Ang page ID ng mensahe mula sa page settings (gaya ng config(): hindi mahalaga ang laki ng titik ng pangalan mula sa order). */
    private function pageId(BotcakeMessage $m): string
    {
        return trim((string) $this->settings->get($m->page_name, 'botcake', 'page_id'));
    }

    /** Tapos na ang pool sa mensahe: ang gap ng customer, saka ang lock na kinuha ng pool. */
    public function afterPool(string $key, string $owner): void
    {
        Cache::put($key . ':gap', 1, $this->gap());
        Cache::restoreLock($key, $owner)->release();
    }

    /**
     * Namatay ang pool habang nagpapadala ang mensahe: unknown kapag natawag na ang send_flow (gaya ng killed), kung hindi
     * ay uulitin ang tatlong hakbang mula sa simula (ligtas ulitin ang sulat at basa). @return bool true = uulitin
     */
    public function lost(int $id, bool $flowSent): bool
    {
        $m = BotcakeMessage::whereKey($id)->where('status', 'sending')->first();
        if (!$m) return false;
        // Sa pool, ang "natawag na" ay kapag talagang lumabas ang send_flow (called_at ng ticket), hindi kapag naitala ang
        // hakbang (naitatala ito habang naghihintay pa sa lane ng page).
        if ($flowSent) {
            BotcakeMessage::whereKey($id)->where('status', 'sending')->update(['status' => 'unknown', 'reason' => self::UNSURE . '; the send pool stopped. Check Botcake before sending again']);
            return false;
        }
        BotcakeMessage::whereKey($id)->update(['steps' => null]);

        return true;
    }

    /** Pumalya ang pool sa gitna ng mensahe (hal. database): gaya ng error sa process(), unknown kapag natawag na ang send_flow. */
    public function poolError(int $id, Throwable $e, bool $flowSent): void
    {
        $m = BotcakeMessage::whereKey($id)->where('status', 'sending')->first();
        if (!$m) return;
        $steps = (array) ($m->steps ?? []);
        [$status, $why] = $flowSent ? ['unknown', self::UNSURE] : ['failed', 'Error'];
        $this->finish($m, $status, $why . ': ' . mb_substr($e->getMessage(), 0, 200), null, $steps);
    }

    /** Ang page settings na kailangan ng tatlong hakbang (pati ang token), o null kapag may kulang. */
    public function config(string $page): ?array
    {
        $cfg = [];
        foreach (Chatblast::REQUIRED as $key) $cfg[$key] = trim((string) $this->settings->get($page, 'botcake', $key));

        return in_array('', $cfg, true) ? null : $cfg;
    }

    /** Ang tatlong hakbang, naghihintay: bawat request ng stepper ay tinatawag dito mismo. */
    private function sendSteps(BotcakeMessage $m, array $cfg): void
    {
        $client = app(BotcakeClient::class)->shared(sha1($cfg['token']));
        $steps = $this->stepper($m, $cfg);
        while ($steps->valid()) {
            $q = $steps->current();
            $steps->send($client->call($q['method'], $q['path'], $q['data'], $cfg['token'], $q['onlyRateLimit']));
        }
    }

    /**
     * Ang tatlong hakbang: isulat ang field, basahin ulit, i-send ang flow. Generator: nagbibigay ng bawat request
     * (method, path, data, onlyRateLimit) at tumatanggap ng sagot nito (http, body, attempts), kaya pareho ang takbo para
     * sa naghihintay (sendSteps) at sa botcake:send-pool. Ang mga hakbang, status at dahilan ay dito lang.
     */
    public function stepper(BotcakeMessage $m, array $cfg): \Generator
    {
        $base   = '/pages/' . rawurlencode($cfg['page_id']);
        $field  = $base . '/customer/' . rawurlencode((string) $m->psid) . '/customer_fields';
        $steps  = [];

        // Bawat hakbang ay itinatala bago at pagkatapos tawagin, para may bakas kahit pinatay ang job (o ang pool) sa gitna.
        $call = function (string $name, string $method, string $path, array $data, bool $onlyRateLimit = false) use ($m, &$steps) {
            $steps[] = ['step' => $name, 'method' => $method, 'path' => $path, 'request' => $data, 'http' => null, 'attempts' => 0, 'response' => '', 'at' => now()->toIso8601String()];
            $this->saveSteps($m, $steps);
            $r = yield ['step' => $name, 'method' => $method, 'path' => $path, 'data' => $data, 'onlyRateLimit' => $onlyRateLimit];
            $steps[count($steps) - 1] = array_merge(end($steps), ['http' => $r['http'], 'attempts' => $r['attempts'], 'response' => $this->trim($r['body'])]);
            $this->saveSteps($m, $steps);
            return $r;
        };
        $step = fn (string $name, string $method, string $path, array $data, bool $onlyRateLimit = false) => $call($name, $method, $path, $data, $onlyRateLimit);
        $authFail = fn (array $r) => in_array($r['http'], [401, 403], true);
        $ok = fn (array $r) => $r['http'] >= 200 && $r['http'] < 300 && is_array($r['body']) && ($r['body']['success'] ?? null) === true;

        // 1. Isulat ang custom field.
        $w = yield from $step('write', 'POST', $field, ['data' => [['id' => $cfg['field.message'], 'value' => (string) $m->text]]]);
        if ($authFail($w)) { $this->tokenInvalid($m, $w['http'], $steps); return; }
        if (!$ok($w)) { $this->finish($m, 'failed', 'The custom field was not written (HTTP ' . $w['http'] . ')', $w['http'], $steps); return; }

        // 2. Basahin ulit: dapat eksaktong ang text ang laman, kung hindi ay walang padala.
        // A broadcast row skips the read-back: two calls per customer instead of three, so a page sends half again as
        // many per minute; the write's success:true is its check. In-transit and Delivering chatblast still read back.
        // services.botcake.chatblast_read_back (on by default) can turn it off for real in-transit and delivering sends, one
        // call fewer each; a test send always reads back: it is what proves a page's setup.
        if ($m->kind !== Broadcast::KIND && ($m->is_test || config('services.botcake.chatblast_read_back', true))) {
            $r = yield from $step('read', 'GET', $field, []);
            if ($authFail($r)) { $this->tokenInvalid($m, $r['http'], $steps); return; }
            $value = $this->fieldValue($r['body'], $cfg['field.message']);
            if (!$ok($r) || $value !== (string) $m->text) {
                $why = !$ok($r) ? 'The custom field could not be read (HTTP ' . $r['http'] . ')' : ($value === null ? 'Field ' . $cfg['field.message'] . ' is missing in the read-back' : 'The field holds a different text in the read-back');
                $this->finish($m, 'field_mismatch', $why . '; not sent', $r['http'], $steps);
                return;
            }
        }

        // 3. I-send ang flow. Hindi ligtas ulitin: ang 429 lang ang inuulit; ang 5xx o walang sagot ay "unknown".
        // A broadcast row sends the flow picked for its page (its vars), never the page's flow.shipping in its place.
        // Spec 359: success:false with pages_utility_messaging is a certain "not sent" that comes and goes per call, so
        // send_flow is called again at once, up to utilityTries() calls in all. The field still holds the checked text and
        // the run keeps its customer lock: no new write or read-back. Every other answer ends the run as before.
        $flowId = $m->kind === Broadcast::KIND ? Broadcast::flowId($m) : (int) $cfg['flow.shipping'];
        $tries = $this->utilityTries();
        for ($try = 1; ; $try++) {
            $f = yield from $step('flow', 'POST', $base . '/flows/send_flow', ['psid' => (string) $m->psid, 'flow_id' => $flowId], true);
            if ($authFail($f)) { $this->tokenInvalid($m, $f['http'], $steps); return; }
            // Hindi tiyak: walang sagot, 408, 5xx, o 2xx na walang malinaw na success. Ang success:false lang ang tiyak na "hindi".
            $refused = is_array($f['body']) && array_key_exists('success', $f['body']) && $f['body']['success'] === false;
            if ($f['http'] === 0 || $f['http'] === 408 || $f['http'] >= 500 || ($f['http'] >= 200 && $f['http'] < 300 && !$ok($f) && !$refused)) {
                $this->finish($m, 'unknown', self::UNSURE . ' (HTTP ' . $f['http'] . '); check Botcake before sending again', $f['http'], $steps);
                return;
            }
            if ($ok($f)) break;
            if ($refused && $try < $tries && self::utilityRefused($f['body'])) continue;
            $this->finish($m, 'failed', 'The flow was not sent (HTTP ' . $f['http'] . ')', $f['http'], $steps);
            return;
        }

        $this->finish($m, 'sent', null, $f['http'], $steps);
        // Matagumpay na test (sulat, basa at flow: lahat 2xx): ang page ay Ready na (ChatblastReady). Kapag nagbago ang setup
        // habang ipinapadala (hal. ibang field mula sa dropdown), ang lumang setup ang nasubukan, hindi ang bago: walang tatak.
        // A broadcast test may use another flow than flow.shipping: it does not mark the page Ready.
        if ($m->is_test && $m->kind !== Broadcast::KIND) {
            $current = [];
            foreach (Chatblast::REQUIRED as $key) $current[$key] = trim((string) $this->settings->get($m->page_name, 'botcake', $key));
            if ($current === $cfg) $this->settings->set($m->page_name, 'botcake', 'test_ok', now('Asia/Manila')->format('Y-m-d H:i:s'), false, null, true);
        }
    }

    /**
     * The refused answer (success:false, checked by the caller) names pages_utility_messaging. Botcake's and Meta's text is
     * data: only this fixed substring is looked for, anywhere in the answer.
     */
    private static function utilityRefused(array $body): bool
    {
        return str_contains((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), self::UTILITY_REFUSAL);
    }

    /** Ang laman ng field sa sagot ng GET customer_fields (listahan sa data, o listahan mismo), o null kapag wala. */
    private function fieldValue(mixed $body, string $fieldId): ?string
    {
        $rows = is_array($body) ? ($body['data'] ?? (array_is_list($body) ? $body : [])) : [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) continue;
            // Ang id o ang custom_field_id: alinman ang tumugma sa field.
            if ((string) ($row['id'] ?? '') === $fieldId || (string) ($row['custom_field_id'] ?? '') === $fieldId) {
                return isset($row['value']) ? (string) $row['value'] : null;
            }
        }

        return null;
    }

    /** 401/403: invalid ang token (gaya ng sync), at ang iba pang naka-queue ng page ay hindi na itinutuloy. */
    private function tokenInvalid(BotcakeMessage $m, int $http, array $steps): void
    {
        $this->sync->tokenStatus($m->page_name, 'invalid');
        $this->finish($m, 'failed', 'Token invalid (HTTP ' . $http . '); fix the token on /page-settings', $http, $steps);
        // A broadcast row never becomes "ready" (that is the waybill list's Send all ready): the page pauses in its
        // broadcasts instead, and its queued rows wait there.
        BotcakeMessage::where('page_name', $m->page_name)->where('status', 'queued')->where('id', '<>', $m->id)->where('kind', '<>', Broadcast::KIND)
            ->update(['status' => 'ready', 'reason' => 'Stopped: token invalid']);
        app(Broadcast::class)->pausePageEverywhere($m->page_name, 'Token invalid (HTTP ' . $http . '); fix the token on /page-settings, then Resume');
    }

    private function saveSteps(BotcakeMessage $m, array $steps): void
    {
        BotcakeMessage::whereKey($m->id)->update(['steps' => json_encode($steps, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)]);
    }

    private function finish(BotcakeMessage $m, string $status, ?string $reason, ?int $http, array $steps): void
    {
        $m->fill([
            'status' => $status, 'reason' => $reason, 'last_http' => $http, 'steps' => $steps,
            'sent_at' => $status === 'sent' ? now() : $m->sent_at,
        ])->save();
        // Ang sagot ng Facebook sa flow o sa field step na hindi maabot ang customer (#551, #10 ng window): may marka (CustomerReach).
        if ($status === 'failed' && $steps) {
            $said = implode("\n", array_map(fn ($s) => is_array($s) && in_array($s['step'] ?? '', ['flow', 'write'], true) ? (string) ($s['response'] ?? '') : '', $steps));
            CustomerReach::note($this->pageId($m), (string) $m->psid, $said);
        }
        // A broadcast page's fail streak and auto-pause (20 in a row, or a restricted page).
        if ($m->kind === Broadcast::KIND) app(Broadcast::class)->finished($m, $status, $steps);
    }

    /** Ang sagot, pinaikli para sa talaan. */
    private function trim(mixed $body): string
    {
        $text = is_string($body) ? $body : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        return mb_strlen($text) > self::BODY_MAX ? mb_substr($text, 0, self::BODY_MAX) . '…' : $text;
    }
}
