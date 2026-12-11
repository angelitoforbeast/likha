<?php

namespace App\Support;

use App\Models\PageSetting;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368d slice A item 3: the server's own pages and users that have no company row yet. While one company is active
 * they are the server's company by default; once a second company is active a page with no row belongs to no company
 * (D9). So `company:activate` refuses while any is left, and `company:tag-own` writes the server's company row for them.
 *
 * - A page: a page name with an active page_settings row and no active company row (page, provider `site`, key `company`)
 *   for any spelling of it (Company::pageKey). The reserved "all pages" names (`_all`, `_all@<co>`) are not pages.
 * - A user: every user (a user has no active flag; any user can sign in) with no `company.user.<id>` row.
 * - A row naming any company counts as a row (an inactive company's page moved in before activation stays its own).
 *
 * Bounded: page_settings and users are read by id in chunks; the writes go in batches of BATCH, each batch logged
 * (COMPANY_TAG_OWN).
 */
final class CompanyOwnTags
{
    public const BATCH = 200;
    /** How many names the refusal of company:activate prints per kind. */
    public const SHOW = 20;
    public const LOG = 'COMPANY_TAG_OWN';
    public const SOURCE = 'company:tag-own';
    private const CHUNK = 5000;

    /** @return list<string> the untagged pages, one spelling per page (the first row's), in the order of their first row */
    public static function pages(): array
    {
        if (!Schema::hasTable('page_settings')) return [];
        $tagged = [];
        foreach (PageSetting::where('provider', Company::PROVIDER)->where('key', Company::KEY)->where('active', true)->get() as $s) {
            if (trim((string) $s->plainValue()) !== '') $tagged[Company::pageKey($s->page_name)] = true;
        }
        $out = [];
        PageSetting::query()->where('active', true)->select(['id', 'page_name'])->chunkById(self::CHUNK, function ($rows) use (&$out, $tagged) {
            foreach ($rows as $r) {
                $k = Company::pageKey($r->page_name);
                if ($k === '' || isset($tagged[$k]) || isset($out[$k]) || self::reserved($k)) continue;
                $out[$k] = (string) $r->page_name;
            }
        });

        return array_values($out);
    }

    /** @return array<int, string> user id => email of the users with no company row, by id */
    public static function users(): array
    {
        if (!Schema::hasTable('users') || !Schema::hasTable('app_settings')) return [];
        $tagged = [];
        foreach (DB::table('app_settings')->where('key', 'like', Company::USER_PREFIX . '%')->get(['key', 'value']) as $r) {
            $id = (int) substr((string) $r->key, strlen(Company::USER_PREFIX));
            if ($id > 0 && trim((string) $r->value) !== '') $tagged[$id] = true;
        }
        $out = [];
        DB::table('users')->select(['id', 'email'])->orderBy('id')->chunkById(self::CHUNK, function ($rows) use (&$out, $tagged) {
            foreach ($rows as $r) if (!isset($tagged[(int) $r->id])) $out[(int) $r->id] = (string) $r->email;
        });

        return $out;
    }

    /**
     * Why company:activate must wait, or null: the untagged pages and users, at most SHOW of each, with the counts.
     *
     * @return array{pages: list<string>, users: array<int, string>, page_count: int, user_count: int}|null
     */
    public static function missing(): ?array
    {
        $pages = self::pages();
        $users = self::users();
        if ($pages === [] && $users === []) return null;

        return ['pages' => array_slice($pages, 0, self::SHOW), 'users' => array_slice($users, 0, self::SHOW, true),
            'page_count' => count($pages), 'user_count' => count($users)];
    }

    /**
     * Writes the server's company row for every untagged page and user, BATCH at a time, each batch logged. With $dryRun
     * nothing is written. $line gets one line per batch. Returns the counts.
     *
     * @return array{pages: int, users: int}
     */
    public static function tag(bool $dryRun, ?callable $line = null): array
    {
        $co = Company::default();
        $line ??= fn (string $s) => null;
        $pages = self::pages();
        $users = self::users();
        $verb = $dryRun ? 'Would tag' : 'Tagged';

        foreach (array_chunk($pages, self::BATCH) as $batch) {
            if (!$dryRun) {
                $settings = app(PageSettings::class);
                foreach ($batch as $page) $settings->set($page, Company::PROVIDER, Company::KEY, $co, false, null, true, self::SOURCE);
                self::log('pages', $co, count($batch), $batch[0], $batch[count($batch) - 1]);
            }
            $line("{$verb} " . count($batch) . " page(s) as {$co}: " . implode(', ', $batch));
        }
        foreach (array_chunk($users, self::BATCH, true) as $batch) {
            $ids = array_keys($batch);
            if (!$dryRun) {
                $now = now();
                DB::transaction(function () use ($ids, $co, $now) {
                    // Only users still without a row (another process may have tagged one meanwhile).
                    $keys = array_map(fn (int $id) => Company::USER_PREFIX . $id, $ids);
                    $have = DB::table('app_settings')->whereIn('key', $keys)->pluck('key')->all();
                    $rows = [];
                    foreach (array_diff($keys, $have) as $key) $rows[] = ['key' => $key, 'value' => $co, 'created_at' => $now, 'updated_at' => $now];
                    if ($rows) DB::table('app_settings')->insert($rows);
                });
                Company::flush();
                self::log('users', $co, count($ids), $ids[0], $ids[count($ids) - 1]);
            }
            $line("{$verb} " . count($ids) . " user(s) as {$co}: " . implode(', ', array_map(fn ($id) => "#{$id} {$batch[$id]}", $ids)));
        }

        return ['pages' => count($pages), 'users' => count($users)];
    }

    private static function reserved(string $key): bool
    {
        $all = mb_strtolower(Company::ALL_PAGE);

        return $key === $all || str_starts_with($key, $all . '@');
    }

    private static function log(string $kind, string $co, int $count, mixed $first, mixed $last): void
    {
        try {
            Log::notice(self::LOG, ['company' => $co, 'kind' => $kind, 'count' => $count, 'first' => $first, 'last' => $last,
                'by' => get_current_user(), 'at' => now()->toDateTimeString()]);
        } catch (\Throwable) {
        }
    }
}
