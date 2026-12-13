<?php

namespace App\Support\CompanyMove;

use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Support\Facades\DB;

/**
 * Spec 372, owner's ruling (2026-12-13): page names that belong to the moving company although the target's own company
 * uses them too (database/company_move/pages.php, config company_move.pages_file). The target's own orders under such a
 * name keep the target's company through their macro_output_pages row (pin()); the name's company row becomes the moving
 * company's (Writer::pageCompany with retag).
 */
final class AssignedPages
{
    /** @var array<string, array<string, string>>|null company => page key => name */
    private static ?array $list = null;

    /** @return array<string, array<string, string>> company => page key => name */
    public static function all(): array
    {
        if (self::$list !== null) return self::$list;
        $file = (string) config('company_move.pages_file');
        $raw = is_file($file) ? require $file : [];
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $co => $names) {
            foreach ((array) $names as $name) {
                $k = Company::pageKey((string) $name);
                if ($k !== '') $out[mb_strtolower((string) $co)][$k] = trim((string) $name);
            }
        }

        return self::$list = $out;
    }

    /** @return array<string, string> page key => name, the names assigned to $co */
    public static function of(string $co): array
    {
        return self::all()[mb_strtolower($co)] ?? [];
    }

    /** The company a page name is assigned to, or null. */
    public static function owner(?string $page): ?string
    {
        $k = Company::pageKey($page);
        if ($k === '') return null;
        foreach (self::all() as $co => $names) {
            if (isset($names[$k])) return $co;
        }

        return null;
    }

    /** Whether $page is assigned to a company other than this server's own (company:tag-own leaves it to the move). */
    public static function elsewhere(?string $page): bool
    {
        $co = self::owner($page);

        return $co !== null && $co !== Company::default();
    }

    public static function flush(): void
    {
        self::$list = null;
    }

    /**
     * The target's own orders under $page (outside the moved range): [ids with a row of the target's company (NULL or
     * the slug), ids with no row, ids with a row of another company].
     *
     * @return array{own: array<int, int>, none: array<int, int>, other: array<int, int>}
     */
    public static function targetOrders(Context $ctx, string $page): array
    {
        [$lo, $hi] = $ctx->range('macro_output');
        $mysql = in_array($ctx->target()->getDriverName(), ['mysql', 'mariadb'], true);
        $ids = Company::pageOrdersQuery($page, $mysql)->where(fn ($q) => $q->where('mo.id', '<', $lo)->orWhere('mo.id', '>', $hi))
            ->orderBy('mo.id')->pluck('mo.id')->map(fn ($v) => (int) $v)->all();
        $out = ['own' => [], 'none' => [], 'other' => []];
        $own = Company::default();
        $rows = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($ctx->target()->table(OrderPages::TABLE)->whereIn('macro_output_id', $chunk)->get(['macro_output_id', 'host_scope']) as $r) {
                $rows[(int) $r->macro_output_id] = mb_strtolower(trim((string) ($r->host_scope ?? '')));
            }
        }
        foreach ($ids as $id) {
            if (!array_key_exists($id, $rows)) $out['none'][] = $id;
            elseif ($rows[$id] === '' || $rows[$id] === $own) $out['own'][] = $id;
            else $out['other'][] = $id;
        }

        return $out;
    }

    /**
     * Setup, before the name's company row changes: every own order of the target under $page gets a macro_output_pages
     * row that names the target's company (a missing row is written, a NULL one is set), so it stays the target's when the
     * name becomes the moving company's. Rows of another company are left alone. Returns the rows written or set.
     */
    public static function pin(Context $ctx, string $page): int
    {
        $own = Company::default();
        $o = self::targetOrders($ctx, $page);
        $n = 0;
        $db = $ctx->target();
        foreach (array_chunk($o['none'], 500) as $chunk) {
            // only the orders that still have no row (checked here, no INSERT IGNORE: a row written since stays as it is)
            $have = $db->table(OrderPages::TABLE)->whereIn('macro_output_id', $chunk)->pluck('macro_output_id')->map(fn ($v) => (int) $v)->flip();
            $new = array_values(array_filter($chunk, fn ($id) => !$have->has((int) $id)));
            if ($new === []) continue;
            $db->table(OrderPages::TABLE)->insert(array_map(fn ($id) => ['macro_output_id' => $id, 'page_id' => null, 'host_scope' => $own,
                'created_at' => null], $new));
            $n += count($new);
        }
        foreach (array_chunk($o['own'], 500) as $chunk) {
            $n += $db->table(OrderPages::TABLE)->whereIn('macro_output_id', $chunk)->where(fn ($q) => $q->whereNull('host_scope')->orWhere('host_scope', ''))
                ->update(['host_scope' => $own]);
        }

        return $n;
    }
}
