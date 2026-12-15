<?php

namespace App\Services\SiteReads\Pages\Shipping;

use App\Services\SiteReads\Pages\WholeTimeLimit;
use App\Models\User;
use App\Services\Jnt\HoldDownloadReport;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use Illuminate\Http\Request;

/**
 * Spec 397: /jnt/hold/download (the HOLD orders list, 100 a page, newest first) for the bot. `from`/`to` as
 * ShippingDates, `page_name` (the page's PAGE filter), `q`, `p` (the list page). It opens under the Hold menu link.
 */
class HoldDownloadRead implements PageRead, PageReadLimits, WholeTimeLimit
{
    public function key(): string
    {
        return 'hold-download';
    }

    public function navPath(): string
    {
        return '/jnt/hold';
    }

    public function rules(): array
    {
        return self::filterRules() + ['p' => ['bail', 'string', 'regex:/^[1-9][0-9]{0,5}$/']];
    }

    /** @return array<string, array<int, string>> the list's filters (the export's too) */
    public static function filterRules(): array
    {
        return ShippingDates::rules() + [
            'page_name' => ['bail', 'string', 'max:200', 'not_regex:/\p{Cc}/u'],
            'q' => ['bail', 'string', 'max:200', 'not_regex:/\p{Cc}/u'],
        ];
    }

    /** The page's request for the filters (its own parameter names). */
    public static function request(array $params): array
    {
        [$from, $to] = ShippingDates::range($params);
        $in = ['date_range' => $from . ' to ' . $to];
        if (isset($params['page_name'])) $in['PAGE'] = $params['page_name'];
        if (isset($params['q'])) $in['q'] = $params['q'];

        return [$from, $to, $in];
    }

    public function maxRows(): int
    {
        return 100;
    }

    public function limitMs(): int
    {
        return 8000;
    }

    public function read(array $params, User $siteUser): array
    {
        [$from, $to, $in] = self::request($params);
        $d = app(HoldDownloadReport::class)->forTeam($params['_team_pages'] ?? null)->page(Request::create('/jnt/hold/download', 'GET', $in), (int) ($params['p'] ?? 1));
        $records = $d['records'];

        return [
            'from' => $from,
            'to' => $to,
            'q' => $d['q'],
            'page_name' => $d['page'],
            'total' => (int) $d['totalHolds'],
            'pages' => collect($d['pages'])->map(fn ($p) => (string) $p)->values()->all(),
            'current_page' => $records->currentPage(),
            'last_page' => $records->lastPage(),
            'per_page' => $records->perPage(),
            'rows' => collect($records->items())->map(fn ($r) => [
                'id' => (int) $r->id,
                'full_name' => $r->full_name,
                'phone_number' => $r->phone_number,
                'address' => $r->address,
                'province' => $r->province,
                'city' => $r->city,
                'barangay' => $r->barangay,
                'status' => $r->status,
                'page' => $r->page,
                'timestamp' => $r->timestamp,
                'ts_date' => $r->ts_date,
                'item_name' => $r->item_name,
                'cod' => $r->cod,
                'waybill' => $r->waybill,
            ])->values()->all(),
        ];
    }
}
