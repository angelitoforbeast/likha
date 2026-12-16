<?php

namespace App\Services\SiteReads\Pages\Checker1;

use App\Models\User;
use App\Services\Checker1\AiCheckerLogs;
use App\Services\SiteReads\Pages\PageQuery;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\PageRefused;
use App\Services\SiteReads\Pages\SiteUser;
use App\Support\AiCheckerAccess;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 394 key `checker1-ai-logs`: AI Checker Logs (/encoder/checker_1/ai-checker/logs), through AiCheckerLogs (the
 * page's own queries): the last 100 batches with their pages and the last 200 per-row AI Fix entries of the company.
 * Only for whom the page opens (AiCheckerAccess: the AI Checker roles and the extra allow list), else 403 `actor`. A read
 * never prunes; it leaves out what the page's prune deletes (older than 90 days). The night run block stays on the site.
 */
final class Checker1AiLogsRead implements PageRead, PageReadLimits
{
    /** The page keeps 90 days (MacroCheckerController::pruneAllCompaniesLogs). */
    public const KEEP_DAYS = 90;

    /** The default row cap (SitePageReadController::MAX_ROWS). */
    public function maxRows(): int
    {
        return \App\Http\Controllers\SitePageReadController::MAX_ROWS;
    }

    /** Spec 408: 8 s (the bot waits 10 s). */
    public function limitMs(): int
    {
        return 8000;
    }

    public function key(): string
    {
        return 'checker1-ai-logs';
    }

    public function navPath(): string
    {
        return '/encoder/checker_1/ai-checker/logs';
    }

    public function rules(): array
    {
        return [];
    }

    /** Spec 398: as the person, in the spec 393 controller (refusals as PageReadRefused). */
    public function read(array $params, User $siteUser): array
    {
        return SiteUser::readAs($siteUser, fn () => $this->build($params, $siteUser));
    }

    private function build(array $params, User $siteUser): array
    {
        if (!AiCheckerAccess::allows()) throw new PageRefused('actor');
        if (!Schema::hasTable('ai_checker_logs')) return ['batches' => [], 'rows' => [], 'capped' => false];

        // What the page shows right after its prune: only the last KEEP_DAYS days (nothing is deleted here).
        $since = now()->subDays(self::KEEP_DAYS);
        // Spec 408: the newest batches through the (batch_id, created_at) index, not a GROUP BY of every row.
        $batches = AiCheckerLogs::latestBatches($since, fn ($q) => PageQuery::get($q))->all();
        $pagesQuery = AiCheckerLogs::pagesQuery(array_values(array_filter(array_map(fn ($b) => $b->batch_id, $batches))));
        AiCheckerLogs::attachPages($batches, $pagesQuery ? PageQuery::get($pagesQuery->where('created_at', '>=', $since)) : []);
        $singles = PageQuery::get(AiCheckerLogs::singlesQuery()->where('created_at', '>=', $since)
            ->select(['id', 'created_at', 'user_name', 'page', 'item', 'outcome', 'final_code', 'duration_ms']));

        return [
            'batches' => array_map(fn ($b) => [
                'batch_id' => (string) $b->batch_id,
                'user_name' => $b->user_name,
                'pages' => array_values(array_map('strval', $b->pages)),
                'target' => (int) ($b->target ?? 0),
                'processed' => (int) $b->processed,
                'fixed' => (int) $b->fixed,
                'partial' => (int) $b->partial,
                'failed' => (int) $b->failed,
                'started_at' => self::manila($b->started_at),
                'finished_at' => self::manila($b->finished_at),
                'seconds' => $b->started_at && $b->finished_at ? (int) \Carbon\Carbon::parse($b->started_at)->diffInSeconds(\Carbon\Carbon::parse($b->finished_at)) : null,
                'avg_ms' => $b->avg_ms === null ? null : (float) $b->avg_ms,
            ], $batches),
            // `rows`: the per-row AI Fix entries.
            'rows' => array_map(fn ($s) => [
                'id' => (int) $s->id,
                'at' => self::manila($s->created_at),
                'user_name' => $s->user_name,
                'page' => $s->page,
                'item' => $s->item,
                'outcome' => $s->outcome,
                'final_code' => $s->final_code,
                'duration_ms' => $s->duration_ms === null ? null : (int) $s->duration_ms,
            ], $singles),
            'capped' => false,
        ];
    }

    /** The page's time: Y-m-d H:i in Manila. */
    private static function manila(mixed $ts): ?string
    {
        return $ts ? \Carbon\Carbon::parse($ts)->timezone('Asia/Manila')->format('Y-m-d H:i') : null;
    }
}
