<?php

/**
 * Spec 409: times the six site reads of spec 409 for ONE company, as their bot reads build them with their default
 * filters (no team). Read-only: it only calls the reports, which send SELECTs and write no row. The only write is the
 * one a page visit makes too: with no supply item dates copy in the cache, the supply read keeps the one it builds. The
 * idle summary is timed live (its range asked by date) and as served (the warm job's copy when there, else live).
 *
 *   SITE_READ_CO=likha SITE_READ_USER=<user id> SITE_READ_RUNS=3 php artisan tinker scripts/409-site-read-timings.php
 *
 * SITE_READ_CO: the company (default: the server's own). SITE_READ_USER: the user the supply and idle summary reads are
 * for (default: the first user of that company). SITE_READ_RUNS: runs per read (default 3). Per read it prints the
 * average and the longest run, the statements per run and the slowest statement. Limits (ms): rts 8000, timetable
 * 12000, hold 8000, hold-download 8000, supply 15000, idle summary 12000 (spec 409; was 4000).
 *
 * Spec 410: hold runs at least 3 times whatever SITE_READ_RUNS says, and says whether its covering index
 * (idx_macro_output_hold_cover, later/ migration) is there. The idle summary is also timed live for one team's reader:
 * SITE_READ_TEAM_USER=<user id>, else the first user of the company whose team sees only some pages (skipped when
 * there is none).
 */

use App\Models\User;
use App\Services\Jnt\HoldDownloadReport;
use App\Services\Jnt\HoldReport;
use App\Services\Jnt\RtsReport;
use App\Services\Jnt\SupplyReport;
use App\Services\Jnt\HoldCoverIndex;
use App\Services\SiteReads\Pages\Checker1\Checker1IdleSummaryRead;
use App\Services\SiteReads\Pages\SiteUser;
use App\Support\IndexHint;
use App\Services\SiteReads\Pages\Reports\EncodingTimetableReport;
use App\Support\Company;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$co = mb_strtolower(trim((string) (getenv('SITE_READ_CO') ?: Company::default())));
$runs = max(1, (int) (getenv('SITE_READ_RUNS') ?: 3));
$userId = (int) (getenv('SITE_READ_USER') ?: 0);
$teamUserId = (int) (getenv('SITE_READ_TEAM_USER') ?: 0);

Company::as($co, function () use ($co, $runs, $userId, $teamUserId) {
    $user = $userId > 0 ? User::find($userId) : User::query()->orderBy('id')->get()->first(fn ($u) => Company::ofUser($u) === Company::current());
    // Spec 410: a reader whose team sees only some of the company's pages.
    $teamUser = $teamUserId > 0 ? User::find($teamUserId) : User::query()->orderBy('id')->get()
        ->first(fn ($u) => Company::ofUser($u) === Company::current() && !empty(SiteUser::teamPages($u, Company::current())));
    $teamPages = $teamUser !== null ? SiteUser::teamPages($teamUser, Company::current()) : null;
    $now = Carbon::now('Asia/Manila');
    $today = $now->toDateString();
    [$holdFrom, $holdTo] = [$now->copy()->startOfMonth()->subMonth()->toDateString(), $today];

    $stmts = [];
    DB::listen(function ($q) use (&$stmts) {
        $stmts[] = ['ms' => (float) $q->time, 'sql' => $q->sql];
    });

    $reads = [
        'rts (8 s)' => fn () => app(RtsReport::class)->build($now->copy()->startOfMonth()->toDateString(), $today),
        'encoding-timetable (12 s)' => function () {
            [$from, $to] = EncodingTimetableReport::range(null, null);

            return EncodingTimetableReport::build($from, $to);
        },
        'hold (8 s)' => fn () => app(HoldReport::class)->build(Request::create('/jnt/hold', 'GET', ['q' => '', 'date_range' => "$holdFrom to $holdTo",
            'group' => 'item_name', 'per_date' => '1', 'lookback_days' => '3', 'as_of_date' => $today])),
        'hold-download (8 s)' => fn () => app(HoldDownloadReport::class)->page(Request::create('/jnt/hold/download', 'GET', ['date_range' => "$holdFrom to $holdTo"]), 1),
        'supply (15 s)' => fn () => app(SupplyReport::class)->build(Request::create('/jnt/supply', 'GET', []), $user),
        'checker1-idle-summary, live (12 s)' => function () use ($user) {
            $today = Carbon::now('Asia/Manila');

            // The same range as the default, asked by date: always the live read (never the copy).
            return (new Checker1IdleSummaryRead())->read(['start' => $today->copy()->subDays(6)->toDateString(), 'end' => $today->toDateString()], $user);
        },
        'checker1-idle-summary, as served (12 s)' => fn () => (new Checker1IdleSummaryRead())->read([], $user),
        // Spec 410: the live read for one team's reader (the default range: a team's view is always read live).
        'checker1-idle-summary, live, team (12 s)' => fn () => (new Checker1IdleSummaryRead())->read([], $teamUser),
    ];

    echo "Spec 409/410 site read timings, company $co, user " . ($user?->id ?? 'none') . ", team user " . ($teamUser?->id ?? 'none')
        . ($teamPages !== null ? ' (' . count($teamPages) . ' pages)' : '') . ", $runs run(s) each (hold at least 3), " . $now->format('Y-m-d H:i') . " Manila\n";
    echo 'hold covering index ' . HoldCoverIndex::NAME . ': ' . (IndexHint::exists(HoldCoverIndex::TABLE, HoldCoverIndex::NAME) ? 'present' : 'missing (hold reads through the ts_date index)') . "\n";
    foreach ($reads as $label => $read) {
        if ($user === null && str_contains($label, 'supply') || $user === null && str_contains($label, 'idle')) {
            echo str_pad($label, 40) . " skipped: no user of the company\n";
            continue;
        }
        if ($teamUser === null && str_contains($label, 'team')) {
            echo str_pad($label, 40) . " skipped: no reader of the company with a team (set SITE_READ_TEAM_USER)\n";
            continue;
        }
        $times = [];
        $count = 0;
        $slow = ['ms' => 0.0, 'sql' => ''];
        $error = null;
        $n = str_starts_with($label, 'hold (') ? max(3, $runs) : $runs;
        for ($i = 0; $i < $n; $i++) {
            $stmts = [];
            $t = hrtime(true);
            try {
                $read();
            } catch (\Throwable $e) {
                $error = class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 160);
                break;
            }
            $times[] = (hrtime(true) - $t) / 1e6;
            $count = count($stmts);
            foreach ($stmts as $s) if ($s['ms'] > $slow['ms']) $slow = $s;
        }
        if ($error !== null) {
            echo str_pad($label, 40) . " error: $error\n";
            continue;
        }
        printf("%s average %7.0f ms, max %7.0f ms, %2d statements, slowest %6.0f ms: %s\n", str_pad($label, 40),
            array_sum($times) / count($times), max($times), $count, $slow['ms'], mb_substr(preg_replace('/\s+/', ' ', $slow['sql']), 0, 140));
    }
});
