<?php

namespace App\Http\Controllers;

use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * /order-encode/telesms (spec 314): ang mga padala ng bagong order sa TeleSMS kada araw (sent, skipped ayon sa dahilan,
 * failed, gave up, queued o paused ngayon), at ang listahan ng failed, gave up at stuck na may "Resend". CEO lang, gaya ng
 * /order-encode/forbeast. Ang mga bilang ay mula sa macro_output_telesms (maliit); ang macro_output ay sa primary key lang.
 */
class OrderEncodeTelesmsController extends Controller
{
    private const LIMIT = 200;
    public const DAYS = [7, 14, 30];

    private function checkAccess(): void
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        if (!\App\Support\AccountRoles::isCeoOrOwner(preg_replace('/\s+/u', ' ', trim((string) $raw))) || !TelesmsOrders::ready()) abort(404);
    }

    public function index(Request $request)
    {
        $this->checkAccess();
        $days = in_array((int) $request->query('days'), self::DAYS, true) ? (int) $request->query('days') : 14;

        $byDay = [];
        foreach (TelesmsOrders::stats($days) as $day => $states) {
            $d = ['day' => $day, 'sent' => 0, 'skipped' => [], 'failed' => [], 'gave_up' => 0, 'waiting' => 0];
            foreach ($states as $state => $n) {
                if ($state === TelesmsOrders::SENT) $d['sent'] += $n;
                elseif ($state === TelesmsOrders::GAVE_UP) $d['gave_up'] += $n;
                elseif (in_array($state, [TelesmsOrders::QUEUED, TelesmsOrders::WAITING, TelesmsOrders::PAUSED], true)) $d['waiting'] += $n;
                elseif (str_starts_with($state, TelesmsOrders::SKIPPED . ':')) $d['skipped'][self::label($state)] = ($d['skipped'][self::label($state)] ?? 0) + $n;
                elseif (str_starts_with($state, TelesmsOrders::FAILED . ':')) $d['failed'][self::code($state)] = ($d['failed'][self::code($state)] ?? 0) + $n;
            }
            ksort($d['skipped']);
            ksort($d['failed']);
            $byDay[] = $d;
        }

        $rows = collect(TelesmsOrders::problems($days, self::LIMIT))->map(fn ($r) => [
            'id' => $r['id'], 'ref' => \App\Services\OrderEncode\ForbeastOrders::ref($r['id']), 'page' => $r['page'], 'name' => $r['name'], 'ordered' => $r['ordered'],
            'state' => $r['stuck'] ? 'stuck (queued, never answered)' : self::label($r['state']),
        ]);

        return view('order-encode.telesms', [
            'days' => $days, 'byDay' => $byDay, 'rows' => $rows,
            'configured' => TelesmsOrders::configured(), 'live' => TelesmsOrders::since() !== null,
            'since' => TelesmsOrders::since()?->setTimezone('Asia/Manila')->format('Y-m-d H:i'),
            'waybills' => \App\Services\Telesms\WaybillFeed::view(), // spec 422
        ]);
    }

    public function resend(int $row)
    {
        $this->checkAccess();
        // Spec 368d B6: another company's order (or one of no company, D9) is not found. One company: no query added.
        if (!\App\Support\Company::single()
            && \App\Services\OrderEncode\OrderPages::companyOf($row, (string) DB::table('macro_output')->where('id', $row)->value('PAGE')) !== \App\Support\Company::current()) {
            abort(404);
        }
        $ref = \App\Services\OrderEncode\ForbeastOrders::ref($row);
        $r = DB::table(TelesmsOrders::TABLE)->where('macro_output_id', $row)->first(['state', 'updated_at']);
        if (!$r) return redirect()->route('order-encode.telesms')->with('error', 'Order ' . $ref . ' was never sent to TeleSMS.');

        // Stuck: queued na hindi nagalaw mula sa huling palit ng estado (hindi mula sa paggawa ng order, kaya ang kare-resend
        // lang ay hindi agad "stuck" habang buhay pa ang job nito).
        $stuck = in_array($r->state, [TelesmsOrders::QUEUED, TelesmsOrders::WAITING], true) && $r->updated_at && \Carbon\Carbon::parse($r->updated_at)->lt(TelesmsOrders::stuckBefore());
        if (!$stuck && !TelesmsOrders::resendable($r->state)) {
            return redirect()->route('order-encode.telesms')->with('status', 'Order ' . $ref . ' is not failed or given up any more.');
        }
        $ok = $stuck ? app(TelesmsOrders::class)->redispatch($row) : app(TelesmsOrders::class)->again($row);

        return redirect()->route('order-encode.telesms')->with($ok ? 'status' : 'error', $ok
            ? 'Order ' . $ref . ' was queued to send again.'
            : 'Not queued: TeleSMS is not set up on this site (URL or key), or the order changed meanwhile.');
    }

    /**
     * Spec 422: the company's switch "Send J&T waybills to TeleSMS" (default off). The first time on, the copy starts
     * telesms.waybill_feed.start_days back; on again later goes on from where it stopped. CEO or Owner, as the page.
     */
    public function waybills(Request $request)
    {
        $this->checkAccess();
        $on = $request->boolean('on');
        app(\App\Services\Telesms\WaybillFeed::class)->setEnabled($on);
        \Illuminate\Support\Facades\Log::notice('TELESMS_WAYBILLS_SWITCH', ['company' => \App\Support\Company::current(), 'on' => $on, 'by' => Auth::id()]);

        return redirect()->route('order-encode.telesms')->with('status', $on
            ? 'J&T waybills will be sent to TeleSMS from the next run (every 5 minutes).'
            : 'J&T waybills are no longer sent to TeleSMS.');
    }

    /** "skipped:invalid_phone" → "skipped: invalid phone"; "failed:422:customer_phone" → "failed: 422 (customer_phone)". */
    public static function label(string $state): string
    {
        $parts = explode(':', $state, 3);
        if (count($parts) === 1) return str_replace('_', ' ', $state);
        if ($parts[0] === TelesmsOrders::FAILED) return 'failed: ' . $parts[1] . (isset($parts[2]) ? ' (' . str_replace(',', ', ', $parts[2]) . ')' : '');

        return $parts[0] . ': ' . str_replace('_', ' ', $parts[1]);
    }

    private static function code(string $state): string
    {
        return explode(':', $state)[1] ?? '?';
    }
}
