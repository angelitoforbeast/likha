<?php

namespace Tests\Feature\Chatblast\Support;

use App\Models\BotcakeMessage;
use App\Models\PageSetting;
use App\Services\Broadcast;
use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 331: the ChatblastReady of base 30efeeca, as the measure of "the same answer". Unchanged except for the namespace,
 * the name, reason() (no cache: each question is worked out again), and $collate: on a test table whose page_name has a
 * collation like production's, SQLite does not carry it through LOWER(TRIM()), so it is named.
 */
class BaseChatblastReady
{
    public const NOT_TESTED = 'Page not ready: needs a test send';
    public const CONFIG = ['page_id', 'token', 'flow.shipping', 'field.message'];
    public const CHECK_KEYS = [ChatblastSetupCheck::CHECK_KEY, ChatblastSetupCheck::DELIVERY_KEY];

    public static string $collate = '';

    public function __construct(private PageSettings $settings)
    {
    }

    public function reason(string $page): ?string
    {
        return $this->fresh($page);
    }

    public function states(): array
    {
        $out = [];
        PageSetting::where('active', true)->where('provider', 'botcake')->whereIn('key', [...self::CONFIG, 'test_ok', ...self::CHECK_KEYS])
            ->where('page_name', '!=', ChatblastSetupCheck::ALL_PAGE)
            ->orderBy('id')->get(['page_name', 'key', 'value', 'created_at', 'created_by'])
            ->each(function ($s) use (&$out) {
                $pk = $this->settings->pageKey($s->page_name);
                $out[$pk] ??= self::blank();
                self::add($out[$pk], $s);
            });
        if (!$out) return [];

        // Wala pang botcake_messages (hal. bago ang migrate ng chatblast): walang totoong padala. Ang oras ng totoong padala
        // ay ang pagka-queue nito (bago basahin ng sender ang setup), hindi ang pagkatapos: ang ipinadala habang nagbabago
        // ang setup ay hindi bilang para sa bagong setup.
        // A broadcast (spec 263) may send another flow: it is not the proof that the page's own setup works.
        $sent = !Schema::hasTable('botcake_messages') ? collect() : BotcakeMessage::where('status', 'sent')->where('is_test', false)->where('kind', '<>', Broadcast::KIND)->whereNotNull('queued_at')
            ->selectRaw('page_name, MAX(queued_at) AS last')->groupBy('page_name')->get();
        foreach ($sent as $row) {
            $pk = $this->settings->pageKey((string) $row->page_name);
            if (!isset($out[$pk])) continue;
            $last = Carbon::parse($row->last)->format('Y-m-d H:i:s');
            $out[$pk]['last_send'] = max($out[$pk]['last_send'] ?? '', $last);
        }

        foreach ($out as $pk => $s) {
            $out[$pk]['blocker'] = self::blocker($s);
            $out[$pk]['tested'] = $out[$pk]['blocker'] === null;
            unset($out[$pk]['check'], $out[$pk]['delivery'], $out[$pk]['system'], $out[$pk]['ids']);
        }

        return $out;
    }

    private function fresh(string $page): ?string
    {
        if ($this->settings->pageKey($page) === ChatblastSetupCheck::ALL_PAGE) return self::NOT_TESTED;
        $rows = $this->settings->pageQuery($page)->where('active', true)->where('provider', 'botcake')
            ->whereIn('key', [...self::CONFIG, 'test_ok', ...self::CHECK_KEYS])->orderBy('id')->get(['key', 'value', 'created_at', 'created_by']);
        $s = self::blank();
        foreach ($rows as $r) self::add($s, $r);
        if ($s['changed'] === null) return self::NOT_TESTED;

        // Ayon sa pageKey (gaya ng states() at ng build): ang page_name ng row ay ang baybay ng PAGE sa order, na maaaring
        // iba-iba (hal. "Page Uno" at "PAGE UNO"); ang eksaktong tugma ay magpapaikot sa row (ready → tinanggihan → ready).
        $trim = DB::getDriverName() === 'pgsql' ? 'BTRIM' : 'TRIM';
        $last = !Schema::hasTable('botcake_messages') ? null : BotcakeMessage::where('status', 'sent')->where('is_test', false)->where('kind', '<>', Broadcast::KIND)->whereNotNull('queued_at')
            ->whereRaw("LOWER($trim(page_name))" . self::$collate . " = ?", [$this->settings->pageKey($page)])->max('queued_at');
        $s['last_send'] = $last ? Carbon::parse($last)->format('Y-m-d H:i:s') : null;

        return self::blocker($s);
    }

    private static function blank(): array
    {
        return ['changed' => null, 'test_ok' => null, 'last_send' => null, 'tested' => false, 'blocker' => null, 'check' => null, 'delivery' => null, 'system' => [], 'ids' => []];
    }

    /** Isang active na row sa kalagayan ng page. */
    private static function add(array &$s, $row): void
    {
        $at = (string) $row->created_at?->format('Y-m-d H:i:s');
        if ($row->key === 'test_ok') { $s['test_ok'] = max($s['test_ok'] ?? '', $at); return; }
        if ($row->key === ChatblastSetupCheck::CHECK_KEY) { $s['check'] = json_decode((string) $row->value, true); return; }
        if ($row->key === ChatblastSetupCheck::DELIVERY_KEY) { $s['delivery'] = json_decode((string) $row->value, true); return; }
        $s['changed'] = max($s['changed'] ?? '', $at);
        // Ang flow at field: kung system (ang setup check) ang sumulat, at ang kasalukuyang ID.
        if (in_array($row->key, ['flow.shipping', 'field.message'], true)) {
            $s['system'][$row->key] = $row->created_by === null;
            $s['ids'][$row->key] = trim((string) $row->value);
        }
    }

    /** Ang dahilan kung bakit hindi Ready (X ng check, hindi delivered, o kailangan ng test), o null. */
    private static function blocker(array $s): ?string
    {
        $check = is_array($s['check']) && isset($s['check']['ok']) ? $s['check'] : null;
        if ($check && !$check['ok']) return 'Page not ready: ' . (((array) ($check['x'] ?? []))[0] ?? 'the setup check failed');
        // Pagkatapos ng pumasang check: ang flow at field ay dapat ang nahanap nito (hindi ibang flow ng tao, kahit may test).
        if ($check && $check['ok']) {
            $names = (array) ($check['names'] ?? []);
            foreach (['flow.shipping' => ['flow', 'flow', 'flow'], 'field.message' => ['field', 'field', 'custom field']] as $key => [$what, $label, $kind]) {
                $found = (string) ($check[$what]['id'] ?? '');
                if ($found !== '' && ($s['ids'][$key] ?? '') !== $found) {
                    return 'Page not ready: the ' . $label . ' ID is not the ' . $kind . ' named ' . ($names[$what] ?? '') . ' (press Test to set it)';
                }
            }
        }
        $d = is_array($s['delivery']) ? $s['delivery'] : null;
        if ($d && ($d['status'] ?? '') === 'not_delivered' && (string) ($d['flow_id'] ?? '') === ($s['ids']['flow.shipping'] ?? '')) return 'Page not ready: Sent ' . (int) ($d['sent'] ?? 0) . ', none delivered (Botcake)';
        if ($s['changed'] === null) return self::NOT_TESTED;

        $tested = ($s['test_ok'] !== null && $s['test_ok'] >= $s['changed']) || ($s['last_send'] !== null && $s['last_send'] >= $s['changed']);
        $byCheck = $check && $check['ok'] && (string) ($check['at'] ?? '') >= $s['changed']
            && ($s['system']['flow.shipping'] ?? false) && ($s['system']['field.message'] ?? false);

        return $tested || $byCheck ? null : self::NOT_TESTED;
    }
}
