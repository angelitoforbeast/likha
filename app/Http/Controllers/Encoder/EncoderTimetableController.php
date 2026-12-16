<?php

namespace App\Http\Controllers\Encoder;

use App\Http\Controllers\Controller;
use App\Services\SiteReads\Pages\Reports\EncodingTimetableReport;
use App\Support\NavAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * /encoder/timetable (spec 265): anong oras natapos ang encoding, ang J&T upload at ang waybill print ng bawat
 * order date. Ang trabaho sa araw D ay para sa orders ng D-1, kaya naka-key sa order date at ang oras ay ang totoong
 * oras (may petsa kapag hindi kinabukasan ng order date).
 *
 * Basa lang, sa live tables: puro SELECT, naka-group sa SQL. Ang staff_events ay sinasala sa created_at range (may
 * index) at isinasama sa macro_output sa primary key; walang bagong table, column o index.
 */
class EncoderTimetableController extends Controller
{
    public const NAV_URL = '/encoder/timetable';

    public const DEFAULT_DAYS = 14;

    public const MAX_DAYS = 62;

    /** Lampas dito (minuto) sa average ng finish ng isang step: naka-highlight ang araw. */
    public const LATE_MINUTES = 30;

    public function index(Request $request)
    {
        $role = preg_replace('/\s+/u', ' ', trim((string) (Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '')));
        if (! NavAccess::allows($role, self::NAV_URL)) {
            abort(403);
        }

        // Spec 393: the range and the rows come from EncodingTimetableReport, the one set of queries the bot's page read uses.
        [$from, $to, $clamped] = EncodingTimetableReport::range($request->query('date_from'), $request->query('date_to'));
        $error = $clamped
            ? 'Hanggang '.self::MAX_DAYS.' araw lang ang puwede; ipinakita ang huling '.self::MAX_DAYS.' araw hanggang '.$to->format('M j, Y').'.'
            : null;
        ['rows' => $rows, 'summary' => $summary, 'oldestDay' => $oldestDay] = EncodingTimetableReport::build($from, $to);

        return view('encoder.timetable', [
            'rows' => $rows,
            'summary' => $summary,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'error' => $error,
            'oldestDay' => $oldestDay,
        ]);
    }

    /** Minuto mula 00:00 ng kinabukasan ng order date. */
    public static function offsetMinutes(string $orderDate, string $at): int
    {
        $base = Carbon::createFromFormat('!Y-m-d', $orderDate)->addDay();

        return (int) floor(($base->diffInSeconds(Carbon::parse($at), false)) / 60);
    }

    /** Oras lang kapag kinabukasan ng order date; may petsa kapag ibang araw (hal. "Nov 14 09:12"). */
    public static function clock(?string $orderDate, ?string $at): string
    {
        if (! $at) {
            return '—';
        }
        $t = Carbon::parse($at);
        $next = Carbon::createFromFormat('!Y-m-d', (string) $orderDate)->addDay()->toDateString();

        return $t->toDateString() === $next ? $t->format('H:i') : $t->format('M j H:i');
    }

    /** Average na offset (minuto) bilang oras; "+1 araw" kapag lumampas sa kinabukasan. */
    public static function offsetClock(?int $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }
        $days = (int) floor($minutes / 1440);
        $rest = $minutes - $days * 1440;
        $text = sprintf('%02d:%02d', intdiv($rest, 60), $rest % 60);
        if ($days > 0) {
            $text .= ' (+'.$days.' araw)';
        }
        if ($days < 0) {
            $text .= ' (order date mismo)';
        }

        return $text;
    }
}
