<?php

namespace App\Services;

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Isang row sa page_item_settings_log (ang edit log ng RTS / promo / COGS sa /owner/private/edit-logs).
 * Ginagamit ng mga sumusulat na wala sa saveItemSetting: delete sa /owner/private, /item/cogs, cogs sync.
 * Tinatawag sa loob ng transaction ng write, kaya sabay ang value at ang log.
 *
 * Spec 368b: a row with a page belongs to its page's company. A COGS row has no page (COGS is per company, not per
 * page): its page_name is '' for the server's own company (as today) and the company's "all pages" name
 * (Company::allPage, `_all@<co>`) for another company, so scope() can tell the companies' COGS rows apart.
 */
class ItemSettingsLog
{
    /** Mga column na idinagdag ng mga sumunod na migration — isinusulat lang kapag nandiyan na. */
    private const OPTIONAL = ['old_promo', 'new_promo', 'old_item_value_ceo', 'new_item_value_ceo', 'scope', 'source', 'old_rts_basis', 'new_rts_basis'];

    public static function write(array $row): void
    {
        if (!Schema::hasTable('page_item_settings_log')) return;

        foreach (self::OPTIONAL as $col) {
            if (array_key_exists($col, $row) && !Schema::hasColumn('page_item_settings_log', $col)) {
                unset($row[$col]);
            }
        }

        DB::table('page_item_settings_log')->insert($row + [
            // Global ang COGS (walang page) sa /item/cogs at cogs sync: '' dahil NOT NULL ang page_name.
            'page_name'  => self::noPage(Company::current()),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** page_name of a log row without a page: '' for the server's own company (today), else `_all@<co>`. */
    public static function noPage(?string $co = null): string
    {
        $co ??= Company::current();

        return $co === Company::default() ? '' : Company::allPage($co);
    }

    /**
     * Keeps the log rows of $co (default: the current company): the rows of its pages and its own rows without a page.
     * One company on the server: no clause (today's SQL).
     */
    public static function scope($query, string $column = 'page_name', ?string $co = null)
    {
        $co ??= Company::current();
        if ($co !== Company::default()) {
            return $query->where(fn ($w) => Company::scope($w, $column, $co)->orWhere($column, self::noPage($co)));
        }
        Company::scope($query, $column, $co);
        $others = array_values(array_diff(Company::allPages(), [Company::allPage($co)]));

        return $others === [] ? $query : $query->whereNotIn($column, $others);
    }
}
