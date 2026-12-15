<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Models\User;
use App\Services\AddressLineCode;
use App\Services\Checker1\Checker1Edits;
use App\Services\Checker1\Checker1Grid;
use App\Services\SiteReads\Pages\PageQuery;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\SiteUser;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 394 key `checker1`: the Checker 1 grid (/encoder/checker_1) of one day, through Checker1Grid (the page's own
 * query): the count chips, the Page list, and one page of rows (newest first). Always paged (PER_PAGE rows; the web page
 * shows every row once a Page is picked), so an answer stays under 1 MiB: long texts are cut at TEXT_MAX characters
 * (named in `cut`). Each row carries updated_at, the token its writes send back. ITEM NAME, COD and the status log
 * only for the roles the page shows them to. Narrowed to the person's team pages (spec 389). No night-run filter.
 */
final class Checker1Read implements PageRead
{
    public const PER_PAGE = 50;
    public const TEXT_MAX = 4000;
    public const MAX_PAGE = 2000;

    public function key(): string
    {
        return 'checker1';
    }

    public function navPath(): string
    {
        return Checker1Access::NAV;
    }

    public function rules(): array
    {
        return [
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'PAGE' => ['sometimes', 'string', 'max:255'],
            'checker' => ['sometimes', 'in:' . implode(',', Checker1Grid::CHECKERS)],
            'status_filter' => ['sometimes', 'in:' . implode(',', Checker1Grid::STATUS_FILTERS)],
            'page' => ['sometimes', 'integer', 'min:1', 'max:' . self::MAX_PAGE],
        ];
    }

    /** Spec 398: as the person, in the spec 393 controller (refusals as PageReadRefused). */
    public function read(array $params, User $siteUser): array
    {
        return SiteUser::readAs($siteUser, fn () => $this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        $date = $params['date'] ?? now(Checker1Grid::TZ)->subDay()->toDateString();
        $pageFilter = $params['PAGE'] ?? null;
        $checker = $params['checker'] ?? null;
        $statusFilter = $params['status_filter'] ?? null;
        $page = (int) ($params['page'] ?? 1);

        $base = Checker1Grid::dayQuery($date);
        SiteUser::narrow($base, 'PAGE', SiteUser::teamPages($siteUser, Company::current()));
        Checker1Grid::filter($base, $pageFilter, $checker);
        // The Page list after the Page and checker filters, as the page's dropdown ("same filter").
        $pages = array_map(fn ($r) => (string) $r->PAGE, PageQuery::get(Checker1Grid::pagesQuery($base)));

        $counts = Checker1Grid::counts($base, fn ($q) => PageQuery::get($q));

        $records = (clone $base);
        Checker1Grid::statusFilter($records, $statusFilter);
        $total = (int) (PageQuery::get((clone $records)->selectRaw('COUNT(*) as n'))[0]->n ?? 0);

        $fields = Checker1Access::fields($siteUser);
        $statusLogs = Checker1Access::showsStatusLogs($siteUser);
        $flags = array_values(array_filter(array_map(fn ($f) => Checker1Edits::EDIT_FLAGS[$f] ?? null, $fields)));
        $cols = array_merge(['id', 'PAGE', 'all_user_input', 'HISTORICAL LOGS', 'APP SCRIPT CHECKER', 'updated_at'], $fields, $flags,
            $statusLogs ? ['status_logs'] : []);
        $rows = PageQuery::get($records->select($cols)->orderByDesc('id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE));

        return [
            'date' => $date,
            'filters' => ['PAGE' => $pageFilter, 'checker' => $checker, 'status_filter' => $statusFilter],
            'counts' => $counts,
            'pages' => $pages,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => $total,
            'last_page' => max(1, (int) ceil($total / self::PER_PAGE)),
            'columns' => $fields,
            'show_status_logs' => $statusLogs,
            'rows' => array_map(fn ($r) => self::row($r, $fields, $statusLogs), $rows),
            'capped' => false,
        ];
    }

    private static function row(object $r, array $fields, bool $statusLogs): array
    {
        $cut = [];
        $text = function (?string $v, string $name) use (&$cut): string {
            $v = (string) $v;
            if (mb_strlen($v) <= self::TEXT_MAX) return $v;
            $cut[] = $name;

            return mb_substr($v, 0, self::TEXT_MAX);
        };
        $values = [];
        $edited = [];
        foreach ($fields as $f) {
            $values[$f] = $text($r->{$f} === null ? null : (string) $r->{$f}, $f);
            $flag = Checker1Edits::EDIT_FLAGS[$f] ?? null;
            if ($flag !== null && !empty($r->{$flag})) $edited[] = $f;
        }
        $out = [
            'id' => (int) $r->id,
            'updated_at' => $r->updated_at === null ? null : (string) $r->updated_at,
            'page' => (string) ($r->PAGE ?? ''),
            'values' => $values,
            'customer_details' => $text($r->all_user_input, 'customer_details'),
            'historical_logs' => $text($r->{'HISTORICAL LOGS'}, 'historical_logs'),
            'red' => array_values(array_intersect(AddressLineCode::red($r->{'APP SCRIPT CHECKER'} ?? ''), $fields)),
            'edited' => $edited,
        ];
        if ($statusLogs) $out['status_logs'] = $text($r->status_logs, 'status_logs');
        $out['cut'] = $cut;

        return $out;
    }
}
