<?php

namespace App\Http\Controllers;

use App\Services\AdsManager\DailyOutputReport;
use App\Support\NavAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * /ads_manager/daily-output (spec 266). Spec 396: the report itself (its reads, rules and definitions) is
 * App\Services\AdsManager\DailyOutputReport, shared with the signed page read; this keeps the page's access check and view.
 */
class AdsDailyOutputController extends Controller
{
    public const NAV_URL = DailyOutputReport::NAV_URL;

    public const MINI_DAYS = DailyOutputReport::MINI_DAYS;

    public const ORDER_AD_SINCE = DailyOutputReport::ORDER_AD_SINCE;

    public const KINDS = DailyOutputReport::KINDS;

    public function index(Request $request, DailyOutputReport $report)
    {
        $role = preg_replace('/\s+/u', ' ', trim((string) (Auth::user()?->employeeProfile?->role ?? Auth::user()?->role ?? '')));
        if (! NavAccess::allows($role, self::NAV_URL)) {
            abort(403);
        }

        return view('ads_manager.daily_output', $report->report(DailyOutputReport::parseDay($request->query('day'))));
    }

    /** Spec 396: kept for callers of the page's matchers (they live in DailyOutputReport). */
    public static function normalize(string $s): string
    {
        return DailyOutputReport::normalize($s);
    }

    /** @param  array<string, string>  $items */
    public static function promoFor(string $campaignName, array $items): ?string
    {
        return DailyOutputReport::promoFor($campaignName, $items);
    }

    /**
     * @param  string[]  $itemNames
     * @return string[]
     */
    public static function matchedItems(string $campaignName, array $itemNames): array
    {
        return DailyOutputReport::matchedItems($campaignName, $itemNames);
    }
}
