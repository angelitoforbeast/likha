<?php

namespace App\Services\SiteReads\Pages;

use App\Http\Controllers\Encoder\EncoderTimetableController as TT;
use App\Models\User;
use App\Services\SiteReads\Pages\Reports\EncodingTimetableReport;

/**
 * Spec 393: /encoder/timetable for the bot (key encoding-timetable). The page's filters (order date from and to; default
 * the 14 order dates to yesterday; reversed swapped; over 62 days the last 62 with `notice: "clamped"`). Newest order
 * date first. Every time is the page's own text (TT::clock: the time alone on the day after the order date, else with
 * its date); the summary's average is minutes after 00:00 of the day after (the bot writes it as the page does).
 * The page's "(walang page)", "(lahat ng page)" and "(lahat)" placeholders are given in English.
 */
final class EncodingTimetableRead implements PageRead, PageReadLimits
{
    private const PLACEHOLDERS = ['(walang page)' => '(no page)', '(lahat ng page)' => '(all pages)', '(lahat)' => '(all)'];

    public function key(): string
    {
        return 'encoding-timetable';
    }

    public function navPath(): string
    {
        return TT::NAV_URL;
    }

    public function rules(): array
    {
        return [
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }

    public function maxRows(): int
    {
        return TT::MAX_DAYS;
    }

    /** Spec 408: 12 s (the bot waits 12 s). */
    public function limitMs(): int
    {
        return 12000;
    }

    public function read(array $params, User $siteUser): array
    {
        [$from, $to, $clamped] = EncodingTimetableReport::range($params['date_from'] ?? null, $params['date_to'] ?? null);
        ['rows' => $rows, 'summary' => $summary, 'oldestDay' => $oldestDay] = EncodingTimetableReport::build($from, $to, $params['_team_pages'] ?? null);

        $text = fn (string $date, ?string $at) => $at ? TT::clock($date, $at) : null;
        $runs = fn (?array $r, string $date) => $r === null ? null : ['finish_text' => $text($date, $r['finish'] ?? null), 'runs' => (int) $r['runs'],
            'done' => (int) $r['done'], 'failed' => (int) $r['failed']];
        $label = fn ($s) => self::PLACEHOLDERS[(string) $s] ?? (string) $s;

        $out = [];
        foreach ($rows as $r) {
            $d = $r['date'];
            $enc = $r['encoding'];
            $w = $r['waybill'];
            $out[] = [
                'date' => $d,
                'no_record' => (bool) $r['no_record'],
                'encoding' => $enc === null ? null : ['start_text' => $text($d, $enc['start']), 'finish_text' => $text($d, $enc['finish']),
                    'orders' => (int) $enc['orders'], 'finisher' => (string) ($enc['finisher'] ?? '?')],
                'jnt' => $runs($r['jnt'], $d),
                'waybill' => $w === null ? null : $runs($w, $d) + ['items' => array_map(fn ($it) => ['label' => $label($it['label']), 'by' => (string) $it['by'],
                    'finish_text' => $text($d, $it['finish']), 'runs' => (int) $it['runs'], 'done' => (int) $it['done'], 'failed' => (int) $it['failed']], $w['items'] ?? [])],
                'excel' => $r['excel'] === null ? null : ['at_text' => $text($d, $r['excel']['at']), 'by' => $r['excel']['by'] === null ? null : (string) $r['excel']['by']],
                'gap_enc_jnt' => $r['gap_enc_jnt'],
                'gap_jnt_waybill' => $r['gap_jnt_waybill'],
                'late' => ['encoding' => !empty($r['late']['encoding']), 'jnt' => !empty($r['late']['jnt']), 'waybill' => !empty($r['late']['waybill'])],
                'pages' => array_map(fn ($p) => [
                    'page' => $label($p['page']),
                    'encoding_finish_text' => $p['encoding'] ? $text($d, $p['encoding']['finish']) : null,
                    'encoding_orders' => $p['encoding'] ? (int) $p['encoding']['orders'] : null,
                    'jnt_finish_text' => $p['jnt'] ? $text($d, $p['jnt']['finish']) : null,
                    'jnt_runs' => $p['jnt'] ? (int) $p['jnt']['runs'] : null,
                    'jnt_done' => $p['jnt'] ? (int) $p['jnt']['done'] : null,
                ], $r['pages']),
            ];
        }

        $steps = [];
        foreach ($summary as $step => $s) {
            $steps[] = ['step' => $step, 'label' => $s['label'], 'days' => (int) $s['days'], 'avg' => $s['avg'], 'worst_date' => $s['worst_date'],
                'worst_text' => $s['worst_date'] ? TT::clock($s['worst_date'], $s['worst_at']) : null];
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'notice' => $clamped ? 'clamped' : null, 'max_days' => TT::MAX_DAYS,
            'late_minutes' => TT::LATE_MINUTES, 'oldest_day' => $oldestDay, 'summary' => $steps, 'rows' => $out];
    }
}
