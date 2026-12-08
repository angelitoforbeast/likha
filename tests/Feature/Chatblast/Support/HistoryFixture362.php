<?php

namespace Tests\Feature\Chatblast\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Spec 362: the rows and the filters the old and the new History queries are compared on (SQLite in the normal suite,
 * MySQL in ChatblastHistoryPerfTest).
 *
 * Rows: every History status and two statuses outside History (ready, queued), each with sent_at and updated_at on
 * every side of the range edges (one second before the start, the start, the middle, the end, one second after the
 * end, and NULL), so a row can be in the range by one date column and out of it by the other; four copies of that
 * across three pages and three sequences (broadcast among them), with shared dates so the id tie-break is used, and
 * fb_name / waybill values for the search, LIKE wildcards and NULL included. The edges follow the bound values the
 * controller uses (Manila day start and end, written as local wall time), for the main range and for today.
 */
final class HistoryFixture362
{
    public const NOW = '2026-10-18 10:00:00';

    public const MAIN = ['from' => '2026-10-14', 'to' => '2026-10-16'];

    public const PAGES = ['Page A', 'Page B', 'Page Ç'];

    public const KINDS = ['delivering', 'in_transit', 'broadcast'];

    public const STATUSES = ['sent', 'unknown', 'failed', 'field_mismatch', 'skipped', 'no_psid', 'no_config', 'ready', 'queued'];

    public const CHIPS = [null, 'sent', 'failed', 'skipped', 'no_psid', 'no_config', 'bogus'];

    /** Insert the rows; returns how many. */
    public static function seed(): int
    {
        $rows = [];
        $i = 0;
        // Today in Manila is 2026-10-18 at NOW (UTC 10:00 = Manila 18:00).
        foreach ([[self::MAIN['from'], self::MAIN['to']], ['2026-10-18', '2026-10-18']] as [$from, $to]) {
            $start = Carbon::parse("$from 00:00:00");
            $end = Carbon::parse("$to 23:59:59");
            $mid = $start->copy()->addSeconds(intdiv($start->diffInSeconds($end), 2));
            $points = [null, $start->copy()->subSecond(), $start, $mid, $end, $end->copy()->addSecond()];
            for ($copy = 0; $copy < 4; $copy++) {
                foreach (self::STATUSES as $s => $status) {
                    foreach ($points as $a => $sentAt) {
                        foreach ($points as $b => $updatedAt) {
                            $i++;
                            $rows[] = [
                                'page_name' => self::PAGES[($i + $copy) % 3], 'kind' => self::KINDS[($i + $s) % 3],
                                'waybill' => 'WB-' . $i, 'day' => 1 + $copy,
                                'fb_name' => [null, 'Buyer ' . $i, 'Ana%Cruz', 'ana_b', 'Buyer'][$i % 5],
                                'psid' => $i % 7 === 0 ? null : 'psid-' . $i, 'text' => 'text ' . $i, 'status' => $status,
                                'attempts' => 0, 'is_test' => false,
                                'sent_at' => $sentAt?->format('Y-m-d H:i:s'), 'updated_at' => $updatedAt?->format('Y-m-d H:i:s'),
                                'created_at' => '2026-10-01 08:00:00',
                            ];
                        }
                    }
                }
            }
        }
        // 180 more in the main range, sent and unknown interleaved by sent_at: each part of the Sent chip's union has
        // more than one page of rows, so pages 2 to 4 need rows past each part's first 100.
        $start = Carbon::parse(self::MAIN['from'] . ' 00:00:00');
        for ($k = 0; $k < 180; $k++) {
            $i++;
            $rows[] = [
                'page_name' => self::PAGES[$k % 3], 'kind' => self::KINDS[$k % 2], 'waybill' => 'WB-' . $i, 'day' => 1,
                'fb_name' => 'Buyer ' . $i, 'psid' => 'psid-' . $i, 'text' => 'text ' . $i, 'status' => $k % 3 === 0 ? 'unknown' : 'sent',
                'attempts' => 0, 'is_test' => false,
                'sent_at' => $start->copy()->addSeconds(1400 * $k)->format('Y-m-d H:i:s'),
                'updated_at' => $start->copy()->addSeconds(1400 * (179 - $k))->format('Y-m-d H:i:s'),
                'created_at' => '2026-10-01 08:00:00',
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) DB::table('botcake_messages')->insert($chunk);

        return count($rows);
    }

    /** The History list queries compared: every chip with every page and two sequences on each range, then search and paging. */
    public static function listQueries(): array
    {
        $ranges = [
            self::MAIN,
            ['from' => '2026-10-16', 'to' => '2026-10-16'],
            [],                                               // default: today
            ['from' => '2026-10-17', 'to' => '2026-10-14'],   // from after to: one day
            ['from' => '2026-01-01', 'to' => '2026-10-16'],   // over 92 days: capped
            ['from' => 'not-a-date', 'to' => '2026-10-16'],
        ];
        $out = [];
        foreach ($ranges as $range) {
            foreach (self::CHIPS as $chip) {
                foreach (['', 'Page A', 'Page Ç', 'Nope'] as $page) {
                    foreach (['', 'in_transit'] as $kind) {
                        $out[] = self::q($range, $chip, ['page' => $page, 'kind' => $kind]);
                    }
                }
            }
        }
        // Each page and sequence alone: together with the counts, the grouped rows (status, sequence, page) cell by cell.
        foreach (self::PAGES as $page) foreach (self::KINDS as $kind) $out[] = self::q(self::MAIN, null, ['page' => $page, 'kind' => $kind]);
        foreach (self::CHIPS as $chip) {
            foreach (['Buyer 1', 'WB-17', 'Ana%', 'ana_', '%', 'zzz', '  Buyer  '] as $search) $out[] = self::q(self::MAIN, $chip, ['q' => $search]);
            foreach (['2', '3', '4', '5', '0', 'x', '-1'] as $p) $out[] = self::q(self::MAIN, $chip, ['p' => $p]);
            $out[] = self::q(self::MAIN, $chip, ['p' => '2', 'page' => 'Page A']);
            $out[] = self::q(['from' => '2026-10-18', 'to' => '2026-10-18'], $chip, ['p' => '2']);
        }

        return $out;
    }

    private static function q(array $range, ?string $chip, array $more): array
    {
        return ['view' => 'history'] + $range + ($chip === null ? [] : ['status' => $chip]) + array_filter($more, fn ($v) => $v !== '');
    }
}
