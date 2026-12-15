<?php

namespace App\Services;

use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 382: fills the Pancake page id mapping (`pancake_id`) from the ads catalog. A Pancake page id is the Facebook page
 * id, and `ad_catalog` holds page_id -> page_name for every page with ads.
 *
 * An unmapped id gets its row only when the catalog has exactly one non-empty name for it (trimmed, case-insensitive) and
 * that name is not in `pancake_id` under another id (the column is unique). Everything else stays unmapped and is counted
 * by reason. An existing mapping is never changed or deleted.
 *
 * Bounded reads only: `pancake_id` by id chunks, `ad_catalog` by primary-key pages (its page_id column has no index),
 * the distinct ids of `pancake_conversations` by keyset pages on its pancake_page_id index. No CREATE TABLE AS SELECT.
 *
 * The mapping table is server-wide (no company key): a page id has one name whichever company owns the page, so the
 * catalog is read for every company here. Which company sees an unmapped id is companyOf().
 */
class PancakeIdAutoMapper
{
    /** ad_catalog rows per primary-key page */
    public const CATALOG_CHUNK = 5000;

    /** pancake_id rows per read */
    public const MAPPING_CHUNK = 1000;

    /** distinct pancake_conversations page ids per read */
    public const IDS_CHUNK = 500;

    public const MAPPED = 'mapped';
    public const NOT_IN_CATALOG = 'not_in_catalog';
    public const SEVERAL_NAMES = 'several_names';
    public const NAME_TAKEN = 'name_taken';
    /** Two or more unmapped ids of one run have the same single catalog name: none of them is mapped (the name is unique). */
    public const SHARED_NAME = 'shared_name';

    public const REASONS = [self::MAPPED, self::NOT_IN_CATALOG, self::SEVERAL_NAMES, self::NAME_TAKEN, self::SHARED_NAME];

    public const LABELS = [
        self::MAPPED => 'mapped',
        self::NOT_IN_CATALOG => 'not in catalog',
        self::SEVERAL_NAMES => 'several names',
        self::NAME_TAKEN => 'name already mapped to another id',
        self::SHARED_NAME => 'name shared by several unmapped ids',
    ];

    public static function ready(): bool
    {
        return Schema::hasTable('pancake_id') && Schema::hasTable('ad_catalog')
            && Schema::hasColumn('ad_catalog', 'page_id') && Schema::hasColumn('ad_catalog', 'page_name');
    }

    /**
     * Maps the given page ids that have no row yet. $dryRun: decide only, write nothing.
     *
     * @param  iterable<mixed>  $pageIds
     * @return array{counts: array<string, int>, rows: list<array{pancake_page_id: string, pancake_page_name: string}>, candidates: list<string>, names: array<string, list<string>>}
     *         counts per reason; rows: the rows written (or, on a dry run, that would be); candidates: the ids that had
     *         no row; names: the catalog names of each candidate
     */
    public function map(iterable $pageIds, bool $dryRun = false): array
    {
        $out = ['counts' => array_fill_keys(self::REASONS, 0), 'rows' => [], 'candidates' => [], 'names' => []];
        if (!self::ready()) return $out;

        $ids = self::cleanIds($pageIds);
        if ($ids === []) return $out;

        [$byId, $byName] = $this->mappings();
        $candidates = array_values(array_filter($ids, fn (string $id) => !isset($byId[$id])));
        $out['candidates'] = $candidates;
        if ($candidates === []) return $out;

        $names = $this->allCompaniesCatalogNames($candidates);
        $out['names'] = $names;

        // The single name of each candidate, and how many candidates claim it.
        $single = [];
        $claims = [];
        foreach ($candidates as $id) {
            $n = $names[$id] ?? [];
            if (count($n) !== 1) continue;
            $single[$id] = $n[0];
            $key = self::nameKey($n[0]);
            $claims[$key] = ($claims[$key] ?? 0) + 1;
        }

        $now = now()->toDateTimeString();
        foreach ($candidates as $id) {
            $n = $names[$id] ?? [];
            if ($n === []) {
                $out['counts'][self::NOT_IN_CATALOG]++;
                continue;
            }
            if (count($n) > 1) {
                $out['counts'][self::SEVERAL_NAMES]++;
                continue;
            }
            $name = $single[$id];
            $key = self::nameKey($name);
            if (isset($byName[$key])) {
                $out['counts'][self::NAME_TAKEN]++;
                continue;
            }
            if ($claims[$key] > 1) {
                $out['counts'][self::SHARED_NAME]++;
                continue;
            }
            $row = ['pancake_page_id' => $id, 'pancake_page_name' => $name];
            if (!$dryRun) {
                // insertOrIgnore: a row another process wrote in the meantime (same id or name, both unique) wins; ours is
                // then not written and counted as taken.
                $written = DB::table('pancake_id')->insertOrIgnore($row + ['created_at' => $now, 'updated_at' => $now]);
                if ($written < 1) {
                    $out['counts'][self::NAME_TAKEN]++;
                    continue;
                }
            }
            $byName[$key] = $id;
            $out['counts'][self::MAPPED]++;
            $out['rows'][] = $row;
        }

        return $out;
    }

    /**
     * Every distinct page id of pancake_conversations, in keyset pages of IDS_CHUNK on the pancake_page_id index.
     *
     * @return list<string>
     */
    public function conversationPageIds(): array
    {
        if (!Schema::hasTable('pancake_conversations')) return [];
        $out = [];
        $after = null;
        do {
            $q = DB::table('pancake_conversations')->select('pancake_page_id')->distinct()
                ->whereNotNull('pancake_page_id')
                ->orderBy('pancake_page_id')
                ->limit(self::IDS_CHUNK);
            if ($after !== null) $q->where('pancake_page_id', '>', $after);
            $page = $q->pluck('pancake_page_id')->map(fn ($v) => (string) $v)->all();
            foreach ($page as $v) $out[] = $v;
            $after = $page === [] ? null : end($page);
        } while (count($page) === self::IDS_CHUNK);

        return self::cleanIds($out);
    }

    /**
     * The ids among $pageIds with no pancake_id row.
     *
     * @param  iterable<mixed>  $pageIds
     * @return list<string>
     */
    public function unmapped(iterable $pageIds): array
    {
        [$byId] = $this->mappings();

        return array_values(array_filter(self::cleanIds($pageIds), fn (string $id) => !isset($byId[$id])));
    }

    /**
     * The distinct non-empty catalog names of each page id (trimmed; one spelling per case-insensitive name: the newest
     * catalog row's). Read in primary-key pages of CATALOG_CHUNK. Every company's rows, by design: a page id has one name
     * whoever owns the page; callers decide the company with companyOf().
     *
     * @param  list<string>  $pageIds
     * @return array<string, list<string>> page id => names (ids not in the catalog are left out)
     */
    public function allCompaniesCatalogNames(array $pageIds): array
    {
        $pageIds = self::cleanIds($pageIds);
        if ($pageIds === [] || !self::ready()) return [];

        $want = array_fill_keys($pageIds, true);
        $found = []; // id => key => [catalog row id, spelling]
        // Keyset pages on the primary key (`id > ? ORDER BY id LIMIT n`): each read is bounded whatever the id gaps
        // (moved rows have ids from 1e9). The page id is matched here, not in SQL: ad_catalog.page_id has no index, and
        // a filter there would let one read run on until it found a full page.
        DB::table('ad_catalog')->select(['id', 'page_id', 'page_name'])
            ->chunkById(self::CATALOG_CHUNK, function ($rows) use ($want, &$found) {
                foreach ($rows as $r) {
                    $pid = trim((string) $r->page_id);
                    if ($pid === '' || !isset($want[$pid])) continue;
                    $name = trim((string) $r->page_name);
                    if ($name === '') continue;
                    $key = self::nameKey($name);
                    if (!isset($found[$pid][$key]) || (int) $r->id > $found[$pid][$key][0]) $found[$pid][$key] = [(int) $r->id, $name];
                }
            });

        $out = [];
        foreach ($found as $pid => $byKey) {
            ksort($byKey);
            $out[(string) $pid] = array_values(array_map(fn ($v) => $v[1], $byKey));
        }

        return $out;
    }

    /**
     * Spec 382: the company of an unmapped page id: Company::ofPage of its catalog name when the catalog has exactly one,
     * else (or when that gives no company) Company::ofPageId. Null: no company found (shown to the default company only).
     * Never decided by a row id.
     *
     * @param  list<string>  $names  the id's catalog names (allCompaniesCatalogNames())
     */
    public static function companyOf(string $pageId, array $names): ?string
    {
        if (count($names) === 1) {
            $co = Company::ofPage($names[0]);
            if ($co !== null) return $co;
        }

        return Company::ofPageId($pageId);
    }

    /**
     * Whether the company $co lists the unmapped id on the Pancake ID Mapping page: its own ids, and for the default
     * company also the ids of no company.
     */
    public static function listedFor(?string $owner, string $co): bool
    {
        return $owner === $co || ($owner === null && Company::isDefault($co));
    }

    /** The case-insensitive, trimmed key of a page name. */
    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim($name), 'UTF-8');
    }

    /**
     * The pancake_id rows, read in id chunks: [page id => row id, name key => page id].
     *
     * @return array{0: array<string, int>, 1: array<string, string>}
     */
    private function mappings(): array
    {
        $byId = [];
        $byName = [];
        if (!Schema::hasTable('pancake_id')) return [$byId, $byName];
        DB::table('pancake_id')->select(['id', 'pancake_page_id', 'pancake_page_name'])
            ->chunkById(self::MAPPING_CHUNK, function ($rows) use (&$byId, &$byName) {
                foreach ($rows as $r) {
                    $pid = trim((string) $r->pancake_page_id);
                    if ($pid !== '') $byId[$pid] = (int) $r->id;
                    $key = self::nameKey((string) $r->pancake_page_name);
                    if ($key !== '') $byName[$key] = $pid;
                }
            });

        return [$byId, $byName];
    }

    /**
     * @param  iterable<mixed>  $ids
     * @return list<string> trimmed, non-empty, unique, in the order given
     */
    private static function cleanIds(iterable $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id !== '') $out[$id] = true;
        }

        return array_map('strval', array_keys($out));
    }
}
