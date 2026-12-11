<?php

namespace App\Services\Jnt;

use App\Support\Company;

/**
 * Spec 368c amendment 1: the company of a J&T waybill row is its host_scope column (from_jnts, from_jnts_2 and the v2
 * staging and winners tables). NULL = the server's own company (every row written before the column, and every row the
 * default company writes). The sender mapping no longer decides whose row it is.
 *
 * - scope(): keeps a company's rows. With one company on the server (Company::single()) no clause is added: today's SQL.
 * - stamp(): the host_scope of a new row: none for the default company (today's insert), else the company.
 * - owns(): whether a stored row (its host_scope value) is a company's, before an upload overwrites it.
 */
final class JntRows
{
    public const COLUMN = 'host_scope';

    /** Keeps the rows of $co (default: the current company); $alias is the table alias or name in the query ('' = none). */
    public static function scope($query, string $alias = '', ?string $co = null)
    {
        if (Company::single()) return $query;

        return Company::scopeHost($query, self::column($alias), $co ?? Company::current());
    }

    /** "<alias>.host_scope", or "host_scope" without an alias. */
    public static function column(string $alias = ''): string
    {
        return ($alias !== '' ? $alias . '.' : '') . self::COLUMN;
    }

    /** @return array<string, string> the column to add to a new row of $co: [] for the default company */
    public static function stamp(?string $co = null): array
    {
        return Company::hostColumns($co);
    }

    /** Whether a row whose host_scope is $stored belongs to $co (NULL or '' = the server's own company). */
    public static function owns(?string $stored, ?string $co = null): bool
    {
        $co ??= Company::current();
        $stored = mb_strtolower(trim((string) $stored));

        return $stored === '' ? Company::isDefault($co) : $stored === $co;
    }
}
