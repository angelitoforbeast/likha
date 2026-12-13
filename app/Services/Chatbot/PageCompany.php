<?php

namespace App\Services\Chatbot;

use App\Support\Company;
use Illuminate\Support\Facades\Cache;

/**
 * Spec 368c D6/D9: the company a page's background work (bot runs, sequences, sends, checks) runs as. Null when the page
 * has no company while two or more companies are active (D9) or its company is not active on this site (D6: no
 * background work for it); the skip is counted per day (`chatbot-company-skips:<date>:no_company|inactive_company`, 3
 * days), as the gateway counts its events. One company: always the server's own company, no query, nothing counted.
 */
final class PageCompany
{
    public const NO_COMPANY = 'no_company';
    public const INACTIVE = 'inactive_company';
    private const KEY = 'chatbot-company-skips:';

    public static function of(?string $page): ?string
    {
        return self::check(Company::ofPage($page));
    }

    public static function ofId(?string $pageId): ?string
    {
        return self::check(Company::ofPageId($pageId));
    }

    /**
     * Spec 368d B2: the pages of $pages that background work runs for, each with the company it runs as (page => company),
     * in the order given. A page with no company (D9) or of an inactive company (D6) is left out and counted, as of()
     * does. One company: every page, as the server's own company (no query).
     *
     * @param iterable<string> $pages
     * @return array<string, string>
     */
    public static function each(iterable $pages): array
    {
        $out = [];
        foreach ($pages as $p) {
            $co = self::of((string) $p);
            if ($co !== null) $out[(string) $p] = $co;
        }

        return $out;
    }

    /**
     * Runs $fn as company $co: as it is when $co is already the current company (one company: no switch, nothing changes),
     * else inside Company::runAs (its config and keys; an inactive company throws CompanyInactive).
     */
    public static function run(string $co, callable $fn): mixed
    {
        return $co === Company::current() ? $fn() : Company::runAs($co, $fn);
    }

    /** The words for a skipped page in a command's output. Not counted. */
    public static function skipReason(?string $page): string
    {
        return self::why($page) === self::INACTIVE ? 'its company is not active on this site.' : 'the page has no company.';
    }

    /** Why a page is skipped: NO_COMPANY, INACTIVE, or null when it runs. Not counted. */
    public static function why(?string $page): ?string
    {
        $co = Company::ofPage($page);

        return $co === null ? self::NO_COMPANY : (Company::isActive($co) ? null : self::INACTIVE);
    }

    /** @return array{no_company: int, inactive_company: int} today's skips (Manila) */
    public static function counts(?string $date = null): array
    {
        $date ??= now('Asia/Manila')->toDateString();

        return [self::NO_COMPANY => (int) Cache::get(self::KEY . $date . ':' . self::NO_COMPANY, 0), self::INACTIVE => (int) Cache::get(self::KEY . $date . ':' . self::INACTIVE, 0)];
    }

    private static function check(?string $co): ?string
    {
        if ($co !== null && Company::isActive($co)) return $co;
        self::count($co === null ? self::NO_COMPANY : self::INACTIVE);

        return null;
    }

    /**
     * Counts one skip of today (NO_COMPANY or INACTIVE). Also used by work that is not a page's, such as a sending broadcast
     * of an inactive company that waits in the feed (spec 368c merge).
     */
    public static function count(string $why): void
    {
        $key = self::KEY . now('Asia/Manila')->toDateString() . ':' . $why;
        try {
            Cache::add($key, 0, now()->addDays(3));
            Cache::increment($key);
        } catch (\Throwable $e) {
            report($e); // a count never stops the skip
        }
    }
}
