<?php

namespace App\Services\SiteReads\Pages\Shipping;

use App\Services\SiteReads\Pages\WholeTimeLimit;
use App\Models\User;
use App\Services\Jnt\HoldDownloadReport;
use App\Services\SiteReads\Pages\PageExport;
use Illuminate\Http\Request;

/**
 * Spec 397 S-397.2: the Hold download page's CSV export for the bot, the same file for the same filters (HoldDownloadReport
 * ::csv, the page's own code), at most MAX_ROWS rows.
 */
class HoldDownloadExport implements PageExport, WholeTimeLimit
{
    public const MAX_ROWS = 20000;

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
        return HoldDownloadRead::filterRules();
    }

    public function limitMs(): int
    {
        return 15000;
    }

    public function export(array $params, User $siteUser): ?array
    {
        [, , $in] = HoldDownloadRead::request($params);
        $file = app(HoldDownloadReport::class)->forTeam($params['_team_pages'] ?? null)->csv(Request::create('/jnt/hold/export', 'GET', $in), self::MAX_ROWS);

        return $file === null ? null : $file + ['type' => 'text/csv; charset=UTF-8'];
    }
}
