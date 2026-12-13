<?php

namespace App\Models;

use App\Support\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368l (i): a row belongs to a company (host_scope; NULL = the server's own company), so two companies with the same
 * page name (a shared channel) keep their own RTS%, promo and comments. Every read and write goes through table() (or the
 * own() scope) and every insert adds hostColumns(). With one company on the server both send the SQL of before.
 */
class PageItemSetting extends Model
{
    /**
     * DB::table('page_item_settings') kept to $co's rows (default: the current company). One company on the server:
     * DB::table() as it is (no clause, nothing read).
     */
    public static function table(?string $co = null): \Illuminate\Database\Query\Builder
    {
        return self::keep(DB::table('page_item_settings'), $co);
    }

    /** Eloquent: PageItemSetting::own()->… is table()'s rule on the model. */
    public function scopeOwn($query, ?string $co = null)
    {
        return self::keep($query, $co);
    }

    /**
     * The host_scope of a new row of $co (default: the current company): none for the server's company, with one company,
     * and before the column is migrated.
     */
    public static function hostColumns(?string $co = null): array
    {
        return Company::single() || !self::hasHost() ? [] : Company::hostColumns($co);
    }

    /** The container key of hasHost()'s answer: [bool, when it was read]. */
    private const HOST_MEMO = 'page_item_settings.has_host';

    /**
     * The column is there (a database before the 368l migration: read by page name, as spec 368b did). Review fix 2:
     * read once per app (a request, a command, a queue worker): "there" is kept for good, "not there" for a minute, so a
     * long-running worker sees the migration without a restart. The migration forgets it in its own process.
     */
    private static function hasHost(): bool
    {
        $app = app();
        if ($app->bound(self::HOST_MEMO)) {
            [$has, $at] = $app->make(self::HOST_MEMO);
            if ($has || microtime(true) - $at < 60) return $has;
        }
        $has = Schema::hasColumn('page_item_settings', 'host_scope');
        $app->instance(self::HOST_MEMO, [$has, microtime(true)]);

        return $has;
    }

    /** The migration added or dropped the column: read it again on the next call. */
    public static function forgetHostColumn(): void
    {
        app()->forgetInstance(self::HOST_MEMO);
    }

    private static function keep($query, ?string $co)
    {
        if (Company::single()) return $query;
        // Before the migration: the company's pages, as before 368l (spec 368b).
        if (!self::hasHost()) return Company::scope($query, 'page_name', $co ?? Company::current());

        return Company::scopeHost($query, 'page_item_settings.host_scope', $co ?? Company::current());
    }

    protected $table = 'page_item_settings';

    protected $fillable = [
        'page_name',
        'item_name',
        'rts_pct',
        'rts_basis',
        'effective_date',
        'comment',
        'item_value_comment',
    ];

    protected $casts = [
        'rts_pct'        => 'decimal:2',
        'effective_date' => 'date',
    ];

    /**
     * Get the latest setting for a page+item as of a given date.
     */
    public static function getFor(string $pageName, string $itemName, string $date): ?self
    {
        return static::where('page_name', $pageName)
            ->where('item_name', $itemName)
            ->where('effective_date', '<=', $date)
            ->orderByDesc('effective_date')
            ->first();
    }
}
