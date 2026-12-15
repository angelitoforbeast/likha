<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use App\Services\Pancake\Retrieve2Report;

/**
 * Spec 396: /pancake/retrieve2 as a page read (key retrieve): one page of the page's rows (200 a page, newest first),
 * with the page's totals, for the page's filters. The rows hold customer conversation text: the reader shows them and
 * keeps nothing.
 */
final class RetrieveRead implements PageRead
{
    use CountsOwnRows;

    /** Spec 398: the 393 controller never cuts a list of this read (it refuses too_large itself). */
    public const ROWS = null;

    public const MAX_PAGE = 10000;

    public function __construct(private readonly Retrieve2Report $report)
    {
    }

    public function key(): string
    {
        return 'retrieve';
    }

    public function navPath(): string
    {
        return '/pancake/retrieve2';
    }

    public function rules(): array
    {
        return RetrieveFilters::rules() + ['page' => ['sometimes', 'string', 'regex:/^[1-9][0-9]{0,4}$/D']];
    }

    /** Spec 398: in the 393 controller, the data with its own row count (CountsOwnRows). */
    public function read(array $params, User $siteUser): array
    {
        return self::unwrap($this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        $f = RetrieveFilters::settle($this->report, $params);
        $page = (int) ($params['page'] ?? 1);
        if ($page > self::MAX_PAGE) throw new PageReadRefused('filters');
        $rows = $this->report->page($f['from'], $f['to'], $f['page'], $f['name'], $page);

        $out = [];
        foreach ($rows->items() as $r) {
            $out[] = [
                'date_created' => (string) ($r->date_created ?? ''), 'page' => (string) ($r->page ?? ''), 'full_name' => (string) ($r->full_name ?? ''),
                'psid' => $r->psid !== null ? (string) $r->psid : null, 'phone_number' => $r->phone_number,
                'customers_chat' => (string) ($r->customers_chat ?? ''), 'shop_details' => (string) ($r->shop_details ?? ''),
            ];
        }

        return ['rows' => count($out), 'data' => [
            'preset' => $f['preset'], 'date_from' => $f['from'], 'date_to' => $f['to'], 'page_contains' => $f['page'], 'name_contains' => $f['name'],
            'tz' => Retrieve2Report::TZ, 'page' => $rows->currentPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total(),
            'last_page' => $rows->lastPage(), 'rows' => $out,
        ]];
    }
}
