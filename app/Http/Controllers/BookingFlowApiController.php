<?php

namespace App\Http\Controllers;

use App\Services\Bookings\BookingError;
use App\Services\Bookings\BookingPages;
use App\Services\Bookings\Bookings;
use App\Services\Bookings\BookingSettings;
use App\Services\Bookings\BookingView;
use App\Services\Bookings\OpenTimes;
use App\Support\BusinessType;
use App\Support\Company;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Spec 412: the booking API the chatbot flow calls through its table steps (an internal API source, spec 355). The rows
 * are shaped as App\Services\Chatbot\TableApi reads them:
 * - GET  /api/bookings/flow/open-times?q=<page | date | service | staff>  (Get row; the answer echoes `lookup` = q)
 * - POST /api/bookings/flow/book    {action, column, value, fields: {page, psid, customer_name, phone, service, staff,
 *   date, time, notes, <custom field keys>}}  (Insert row)
 * - POST /api/bookings/flow/change  {action, column: id | psid, value, fields: {page, action: reschedule | cancel |
 *   confirm, date, time, staff, reason}}  (Update row; 404 = no booking found)
 * The caller must send the company's booking key (X-Booking-Key, or Authorization: Bearer); the key names the company, and
 * the page must be one of that company's, which must be an Appointments company. Refusals are {error, reason} with a
 * short reason the flow's failed port can use. Calls are limited per page; refused keys per address. No customer value
 * is logged.
 */
class BookingFlowApiController extends Controller
{
    public const PER_PAGE = 60;
    public const READS_PER_PAGE = 120;
    public const REFUSED_PER_ADDR = 30;

    public function __construct(private BookingSettings $settings, private Bookings $bookings, private OpenTimes $times)
    {
    }

    public function openTimes(Request $request): JsonResponse
    {
        return $this->run($request, 'open-times', function (string $co) use ($request) {
            $q = is_string($request->query('q')) ? (string) $request->query('q') : '';
            $parts = $q !== '' ? array_map('trim', explode('|', $q)) : [$request->query('page'), $request->query('date'), $request->query('service'), $request->query('staff')];
            [$pageIn, $date, $serviceIn, $staffIn] = array_pad(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $parts), 4, '');
            $page = $this->page($co, $pageIn, self::READS_PER_PAGE);
            $service = $this->bookings->service($co, $page, $serviceIn);
            $staff = $this->bookings->staff($co, $page, $staffIn);
            $day = OpenTimes::day($date);
            if ($day === null) throw BookingError::invalid('Date: a date like 2026-12-18 or Dec 18.');
            $list = $this->times->times($co, $page, $day->toDateString(), $service, $staff);

            return [200, ['lookup' => $q, 'page' => $page, 'date' => $day->toDateString(), 'date_label' => $day->format('l, M j'), 'day' => $day->format('l'),
                'service' => (string) $service->name, 'staff' => $staff ? $staff->label() : 'any',
                'times' => implode(', ', array_map(fn ($o) => OpenTimes::label($o['at']), $list)), 'count' => count($list),
                'first' => $list ? OpenTimes::label($list[0]['at']) : '']];
        });
    }

    public function book(Request $request): JsonResponse
    {
        return $this->run($request, 'book', function (string $co) use ($request) {
            $f = self::fields($request);
            $page = $this->page($co, $f['page'] ?? null, self::PER_PAGE);
            $own = ['page', 'psid', 'customer_name', 'phone', 'service', 'staff', 'date', 'time', 'notes'];
            $a = $this->bookings->book($co, $page, array_intersect_key($f, array_flip($own)) + ['fields' => array_diff_key($f, array_flip($own))], 'messenger');

            return [201, self::row($a, $page) + ['result' => 'inserted']];
        });
    }

    public function change(Request $request): JsonResponse
    {
        return $this->run($request, 'change', function (string $co) use ($request) {
            $body = $request->json()->all();
            $f = self::fields($request);
            $page = $this->page($co, $f['page'] ?? null, self::PER_PAGE);
            $column = is_string($body['column'] ?? null) ? strtolower(trim($body['column'])) : (isset($f['id']) ? 'id' : 'psid');
            $value = is_scalar($body['value'] ?? null) ? trim((string) $body['value']) : trim((string) ($f[$column] ?? ''));
            $a = match ($column) {
                'id' => ctype_digit($value) ? $this->find($co, (int) $value, $page) : null,
                'psid' => $this->bookings->nextOf($co, $page, $value),
                default => throw BookingError::invalid('Find the booking by id or psid.'),
            };
            if ($a === null) throw new BookingError('not_found', 'No booking found.');
            $action = is_string($f['action'] ?? null) ? strtolower(trim($f['action'])) : '';
            $a = match ($action) {
                'reschedule' => $this->bookings->reschedule($co, $a, $f['date'] ?? null, $f['time'] ?? null, $f['staff'] ?? null),
                'cancel', 'confirm' => $this->bookings->setStatus($a, $action, $f['reason'] ?? null),
                default => throw BookingError::invalid('Action: reschedule, cancel or confirm.'),
            };

            return [200, self::row($a, $page) + ['result' => 'updated']];
        });
    }

    private function find(string $co, int $id, string $page): ?\App\Models\Appointment
    {
        try {
            return $this->bookings->appointment($co, $id, $page);
        } catch (BookingError) {
            return null;
        }
    }

    /** The key, the company, the limits, and refusals as {error, reason}. */
    private function run(Request $request, string $what, \Closure $work): JsonResponse
    {
        $addr = 'booking-flow:refused:' . sha1((string) $request->server('REMOTE_ADDR'));
        if (RateLimiter::tooManyAttempts($addr, self::REFUSED_PER_ADDR)) return self::answer(429, ['error' => 'slow_down', 'reason' => 'Too many refused calls. Try again in a minute.']);
        $key = (string) $request->header('X-Booking-Key', '');
        if ($key === '' && preg_match('/^Bearer\s+(\S+)$/i', (string) $request->header('Authorization', ''), $m)) $key = $m[1];
        $co = $this->settings->companyOfKey($key);
        if ($co === null) {
            RateLimiter::hit($addr, 60);

            return self::answer(401, ['error' => 'unauthorized', 'reason' => 'The booking key is missing or wrong.']);
        }
        try {
            return Company::as($co, function () use ($co, $work) {
                if (!BusinessType::appointments($co)) throw new BookingError('off', 'Bookings are for Appointments companies.');
                [$status, $body] = $work($co);

                return self::answer($status, $body);
            });
        } catch (BookingError $e) {
            return self::answer($e->status(), $e->body());
        } catch (Throwable $e) {
            Log::warning('booking flow API failed', ['call' => $what, 'exception' => $e::class]);

            return self::answer(503, ['error' => 'unavailable', 'reason' => 'The booking could not be saved. Try again.']);
        }
    }

    /** The page of the company (any spelling), within its rate limit. */
    private function page(string $co, mixed $page, int $limit): string
    {
        $name = BookingPages::ofCompanyPage($co, $page);
        if ($name === null) throw BookingError::invalid('Page: not a page of this company.');
        $bucket = 'booking-flow:page:' . $co . ':' . md5(Company::pageKey($name)) . ':' . $limit;
        if (RateLimiter::tooManyAttempts($bucket, $limit)) throw new BookingError('invalid', 'Too many booking calls for this page. Try again in a minute.');
        RateLimiter::hit($bucket, 60);
        if (!$this->settings->of($name)['enabled']) throw new BookingError('off', 'Bookings are off for this page.');

        return $name;
    }

    /** The step's values: `fields` of the body (TableApi's default body), else the body itself. Text only. */
    private static function fields(Request $request): array
    {
        $body = $request->json()->all();
        $f = is_array($body['fields'] ?? null) ? $body['fields'] : $body;
        $out = [];
        foreach ($f as $k => $v) if (is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k) && is_scalar($v)) $out[$k] = (string) $v;

        return $out;
    }

    private static function row(\App\Models\Appointment $a, string $page): array
    {
        $start = CarbonImmutable::parse($a->starts_at->format('Y-m-d H:i:s'), OpenTimes::TZ);
        $staff = $a->staff_id ? \App\Models\BookingStaff::find($a->staff_id) : null;
        $service = \App\Models\BookingService::find($a->service_id);

        return ['id' => (int) $a->id, 'page' => $page, 'date' => $start->toDateString(), 'date_label' => $start->format('l, M j'), 'time' => OpenTimes::label($start),
            'staff' => $staff ? $staff->label() : '', 'service' => $service ? (string) $service->name : '', 'status' => (string) $a->status,
            'psid' => (string) ($a->psid ?? '')];
    }

    private static function answer(int $status, array $body): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
