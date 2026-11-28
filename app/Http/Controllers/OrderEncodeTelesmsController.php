<?php

namespace App\Http\Controllers;

use App\Models\MacroOutput;
use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * /order-encode/telesms (spec 314): ang mga padala ng bagong order sa TeleSMS kada araw (sent, skipped ayon sa dahilan,
 * failed, gave up, queued o paused ngayon), at ang listahan ng failed, gave up at stuck na may "Resend". CEO lang, gaya ng
 * /order-encode/forbeast. Ang mga basa ay dumadaan muna sa index ng ts_date (malaki ang macro_output).
 */
class OrderEncodeTelesmsController extends Controller
{
    private const LIMIT = 200;
    public const DAYS = [7, 14, 30];

    private function checkAccess(): void
    {
        $raw = Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '';
        if (preg_replace('/\s+/u', ' ', trim((string) $raw)) !== 'CEO' || !Schema::hasTable('macro_output') || !TelesmsOrders::ready()) abort(404);
    }

    public function index(Request $request)
    {
        $this->checkAccess();
        $days = in_array((int) $request->query('days'), self::DAYS, true) ? (int) $request->query('days') : 14;
        $from = now()->subDays($days - 1)->toDateString();

        $byDay = [];
        foreach (TelesmsOrders::stats($days) as $day => $states) {
            $d = ['day' => $day, 'sent' => 0, 'skipped' => [], 'failed' => [], 'gave_up' => 0, 'waiting' => 0];
            foreach ($states as $state => $n) {
                if ($state === TelesmsOrders::SENT) $d['sent'] += $n;
                elseif ($state === TelesmsOrders::GAVE_UP) $d['gave_up'] += $n;
                elseif ($state === TelesmsOrders::QUEUED || $state === TelesmsOrders::PAUSED) $d['waiting'] += $n;
                elseif (str_starts_with($state, TelesmsOrders::SKIPPED . ':')) $d['skipped'][self::label($state)] = ($d['skipped'][self::label($state)] ?? 0) + $n;
                elseif (str_starts_with($state, TelesmsOrders::FAILED . ':')) $d['failed'][self::code($state)] = ($d['failed'][self::code($state)] ?? 0) + $n;
            }
            ksort($d['skipped']);
            ksort($d['failed']);
            $byDay[] = $d;
        }

        $stuck = self::stuckBefore();
        $rows = MacroOutput::query()->toBase()->where('ts_date', '>=', $from)
            ->where(fn ($q) => $q->where('telesms_state', 'like', TelesmsOrders::FAILED . ':%')->orWhere('telesms_state', TelesmsOrders::GAVE_UP)
                ->orWhere(fn ($s) => $s->where('telesms_state', TelesmsOrders::QUEUED)->where('created_at', '<', $stuck)))
            ->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'PAGE', 'FULL NAME', 'fb_name', 'TIMESTAMP', 'telesms_state', 'created_at'])
            ->map(fn ($r) => [
                'id' => (int) $r->id, 'ref' => \App\Services\OrderEncode\ForbeastOrders::ref((int) $r->id), 'page' => (string) $r->PAGE,
                'name' => trim((string) $r->{'FULL NAME'}) !== '' ? (string) $r->{'FULL NAME'} : (string) $r->fb_name,
                'ordered' => (string) $r->TIMESTAMP,
                'state' => $r->telesms_state === TelesmsOrders::QUEUED ? 'stuck (queued, never answered)' : self::label((string) $r->telesms_state),
            ]);

        return view('order-encode.telesms', [
            'days' => $days, 'byDay' => $byDay, 'rows' => $rows,
            'configured' => TelesmsOrders::configured(), 'live' => TelesmsOrders::since() !== null,
            'since' => TelesmsOrders::since()?->setTimezone('Asia/Manila')->format('Y-m-d H:i'),
        ]);
    }

    public function resend(int $row)
    {
        $this->checkAccess();
        $r = MacroOutput::query()->toBase()->where('id', $row)->first(['id', 'telesms_state', 'created_at']);
        $ref = \App\Services\OrderEncode\ForbeastOrders::ref($row);
        if (!$r) return redirect()->route('order-encode.telesms')->with('error', 'Order ' . $ref . ' was not found.');

        $stuck = $r->telesms_state === TelesmsOrders::QUEUED && $r->created_at && \Carbon\Carbon::parse($r->created_at)->lt(self::stuckBefore());
        if (!$stuck && !TelesmsOrders::resendable($r->telesms_state)) {
            return redirect()->route('order-encode.telesms')->with('status', 'Order ' . $ref . ' is not failed or given up any more.');
        }
        $ok = $stuck ? app(TelesmsOrders::class)->redispatch($row) : app(TelesmsOrders::class)->again($row);

        return redirect()->route('order-encode.telesms')->with($ok ? 'status' : 'error', $ok
            ? 'Order ' . $ref . ' was queued to send again.'
            : 'Not queued: TeleSMS is not set up on this site (URL or key), or the order changed meanwhile.');
    }

    /** Ang naka-queue na hindi nagalaw nang lampas sa oras ng retry (nawala ang job, hal. walang worker): stuck. */
    private static function stuckBefore(): \Carbon\Carbon
    {
        return now()->subHours(TelesmsOrders::retryHours() + 1);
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
