<?php

namespace Tests\Feature\Jnt;

/**
 * Spec 350: made-up from_jnts rows shaped like Incepxion's (2026-12-01): ids in submission_time order with some
 * jitter, a 60-day window of ~9.7% rows that have a status log on the chosen date, ~5 log entries (~500 bytes) a row,
 * In Transit / Delivering / Delivered / For Return / Returned transitions, provinces, shops and items.
 *
 * Everything comes from a seeded generator, so the same id always gives the same row. No real data.
 */
class StatusSummaryFixture
{
    /** Upload times of a day (6 J&T uploads), seconds after midnight. */
    public const SLOTS = [29551, 38825, 48044, 57490, 66832, 75919];

    public const SHOPS = 60;
    public const ITEMS = 200;

    /** @var array<string,mixed> */
    public array $cfg;

    private int $windowStartTs;
    private int $dayEndTs;
    private int $oldStartTs;
    private int $nowTs;

    /**
     * @param array<string,mixed> $cfg
     *   date: the page's date; total: highest id; window_first: first id whose base time is the window start;
     *   noise: 1.0 = live-like rates of odd data, higher = more; now: no log entry after this time.
     */
    public function __construct(array $cfg = [])
    {
        $this->cfg = $cfg + [
            'date'         => '2026-12-01',
            'total'        => 2538690,
            'window_first' => 2097461,
            'noise'        => 1.0,
            'now'          => '2026-12-02 06:00:00',
            'seed'         => 350,
            'old_start'    => '2025-11-20 00:00:00',
            'jitter_before'=> 72000,   // up to 20 h earlier than the id's base time
            'jitter_after' => 14400,   // up to 4 h later
        ];
        $this->dayEndTs      = self::ts($this->cfg['date'] . ' 23:59:59');
        $this->windowStartTs = self::ts($this->cfg['date'] . ' 00:00:00') - 60 * 86400;
        $this->oldStartTs    = self::ts($this->cfg['old_start']);
        $this->nowTs         = self::ts($this->cfg['now']);
    }

    /** A scaled copy: 1/$div of the rows, same shape (same window share, same rows a day per share). */
    public static function scaled(int $div, array $cfg = []): self
    {
        return new self($cfg + ['total' => intdiv(2538690, $div), 'window_first' => intdiv(2097461, $div)]);
    }

    public static function ts(string $s): int
    {
        return (int) (new \DateTimeImmutable($s, new \DateTimeZone('UTC')))->getTimestamp();
    }

    public static function fmt(int $t): string
    {
        return gmdate('Y-m-d H:i:s', $t);
    }

    public static function provinces(): array
    {
        return [
            'METRO-MANILA', 'Metro Manila', 'NCR', 'ncr', 'National Capital Region', 'CAVITE', 'Cavite', 'LAGUNA', 'BULACAN',
            'RIZAL', 'BATANGAS', 'PAMPANGA', 'PANGASINAN', 'QUEZON', 'NUEVA ECIJA', 'NUEVA-ECIJA', 'TARLAC', 'ZAMBALES',
            'ILOCOS NORTE', 'ILOCOS-SUR', 'LA UNION', 'ISABELA', 'CAGAYAN', 'BENGUET', 'ALBAY', 'CAMARINES SUR',
            'SORSOGON', 'MASBATE', 'PALAWAN', 'ORIENTAL MINDORO', 'CEBU', 'Cebu.', 'ILOILO', 'NEGROS OCCIDENTAL',
            'NEGROS_ORIENTAL', 'BOHOL', 'LEYTE', 'SAMAR', 'CAPIZ', 'AKLAN', 'DAVAO DEL SUR', 'DAVAO-DEL-NORTE',
            'SOUTH COTABATO', 'ZAMBOANGA DEL SUR', 'MISAMIS ORIENTAL', 'BUKIDNON', 'LANAO DEL NORTE', 'SULU',
            'COTABATO', 'AGUSAN DEL NORTE', 'SURIGAO DEL SUR', 'TAWI-TAWI', 'UNKNOWN', '', ' ', 'n/a',
        ];
    }

    public static function shop(int $n): string
    {
        return 'Shop ' . str_pad((string) $n, 2, '0', STR_PAD_LEFT) . ($n % 7 === 0 ? ' Official' : '');
    }

    public static function item(int $n): string
    {
        return ($n % 9 === 0 ? '2 x ' : '') . 'ITEM ' . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }

    private function nextSlot(int $t): int
    {
        $day = intdiv($t, 86400) * 86400;
        foreach (self::SLOTS as $s) if ($day + $s > $t) return $day + $s;
        return $day + 86400 + self::SLOTS[0];
    }

    private function slotOn(int $dayTs, int $i): int
    {
        return $dayTs + self::SLOTS[max(0, min(5, $i))];
    }

    /** Base submission time of an id: linear in id, from old_start to the window start, then over the 61 window days. */
    public function baseTime(int $id): int
    {
        $c = $this->cfg;
        if ($id >= $c['window_first']) {
            $span = $this->dayEndTs - $this->windowStartTs;
            $n    = max(1, $c['total'] - $c['window_first'] + 1);
            return $this->windowStartTs + intdiv(($id - $c['window_first']) * $span, $n);
        }
        $span = $this->windowStartTs - $this->oldStartTs;
        return $this->oldStartTs + intdiv(($id - 1) * $span, max(1, $c['window_first'] - 1));
    }

    /**
     * One row (without id when $withId is false), as a from_jnts insert array.
     *
     * @return array<string,mixed>
     */
    public function row(int $id, bool $withId = true): array
    {
        mt_srand($this->cfg['seed'] * 7919 + $id);
        $noise = (float) $this->cfg['noise'];
        $r = fn (float $p) => mt_rand() / mt_getrandmax() < $p * $noise;

        $sub = $this->baseTime($id) - mt_rand(0, $this->cfg['jitter_before']) + mt_rand(0, $this->cfg['jitter_after']);
        $sub = min($sub, $this->dayEndTs);

        $logs = [];
        $upl  = fn (int $t) => 1200000 + intdiv($t - $this->oldStartTs, 86400) * 6 + (array_search($t % 86400, self::SLOTS, true) ?: 0);
        $add  = function (int $t, ?string $to) use (&$logs, $upl) {
            $prev = $logs ? $logs[count($logs) - 1]['to'] : null;
            $logs[] = ['batch_at' => self::fmt($t), 'upload_log_id' => $upl($t), 'from' => $prev, 'to' => $to];
        };

        $t = $this->nextSlot($sub);
        $add($t, mt_rand(1, 10) === 1 ? 'In Transit' : 'Picked Up');
        $day = intdiv($t, 86400) * 86400;

        $transit = mt_rand(2, 5) + (mt_rand(1, 20) === 1 ? mt_rand(3, 12) : 0); // some get stuck for days
        for ($k = 1; $k <= $transit; $k++) $add($this->slotOn($day + $k * 86400, mt_rand(0, 5)), 'In Transit');
        $day += ($transit + 1) * 86400;

        $signing = null;
        $frLabel = function () use ($r) {
            $x = mt_rand(1, 100);
            if ($x <= 5) return 'RTS';
            if ($x <= 8) return 'FOR RETURN ';
            if ($x <= 9) return 'For  Return';
            return 'For Return';
        };
        $outcome = mt_rand(1, 100);
        $slot = mt_rand(0, 1);
        $add($this->slotOn($day, $slot), mt_rand(1, 15) === 1 ? 'Delivering to customer' : 'Delivering');
        if ($outcome <= 60) {
            $done = $this->slotOn($day, mt_rand($slot + 1, 5));
            $signing = $done - mt_rand(60, 5000);
            $add($done, 'Delivered');
        } elseif ($outcome <= 70) {
            $add($this->slotOn($day, mt_rand($slot + 1, 5)), 'Problematic Processing');
            $day += 86400;
            $add($this->slotOn($day, 0), 'Delivering');
            if (mt_rand(1, 10) <= 6) {
                $done = $this->slotOn($day, mt_rand(1, 5));
                $signing = $done - mt_rand(60, 5000);
                $add($done, 'Delivered');
            } else {
                $add($this->slotOn($day, mt_rand(2, 5)), $frLabel());
                $day += mt_rand(1, 2) * 86400;
                $add($this->slotOn($day, mt_rand(0, 5)), 'In Transit');
                $day += mt_rand(2, 6) * 86400;
                $ret = $this->slotOn($day, mt_rand(0, 5));
                $add($ret, 'Returned');
                $signing = mt_rand(1, 3) === 1 ? $ret - 600 : null;
            }
        } elseif ($outcome <= 96) {
            $frAt = mt_rand(1, 2) === 1 ? $this->slotOn($day, mt_rand($slot + 1, 5)) : $this->slotOn($day + 86400, 0);
            $add($frAt, $frLabel());
            $day = intdiv($frAt, 86400) * 86400 + mt_rand(1, 2) * 86400;
            $add($this->slotOn($day, mt_rand(0, 5)), 'In Transit');
            $day += mt_rand(2, 6) * 86400;
            $ret = $this->slotOn($day, mt_rand(0, 5));
            $add($ret, 'Returned');
            $signing = mt_rand(1, 3) === 1 ? $ret - 600 : null;
        } else {
            // For Return, then delivered after all (Delivering after an earlier For Return).
            $add($this->slotOn($day, mt_rand($slot + 1, 5)), $frLabel());
            $day += 86400;
            $add($this->slotOn($day, 0), 'Delivering');
            $done = $this->slotOn($day, mt_rand(1, 5));
            $signing = $done - mt_rand(60, 5000);
            $add($done, 'Delivered');
        }

        // Nothing after "now": the rest hasn't happened yet.
        $logs = array_values(array_filter($logs, fn ($e) => self::ts($e['batch_at']) <= $this->nowTs));
        $last = $logs ? $logs[count($logs) - 1]['to'] : null;
        if ($signing !== null && ($signing > $this->nowTs || !in_array($last, ['Delivered', 'Returned'], true))) $signing = null;

        // Odd data, at low rates.
        if ($logs && $r(0.01)) { $i = mt_rand(0, count($logs) - 1); array_splice($logs, $i, 0, [$logs[$i]]); }
        if (count($logs) > 2 && $r(0.01)) { $i = mt_rand(0, count($logs) - 2); [$logs[$i], $logs[$i + 1]] = [$logs[$i + 1], $logs[$i]]; }
        if ($logs && $r(0.003)) { $i = mt_rand(0, count($logs) - 1); unset($logs[$i]['batch_at']); }
        if ($logs && $r(0.002)) { $i = mt_rand(0, count($logs) - 1); if (isset($logs[$i]['batch_at'])) $logs[$i]['batch_at'] = substr($logs[$i]['batch_at'], 0, 10); }

        $status = $logs ? (string) ($logs[count($logs) - 1]['to'] ?? '') : null;
        $json = $logs ? json_encode($logs, JSON_UNESCAPED_SLASHES) : null;
        if ($r(0.001)) $json = '';
        if ($r(0.001)) $json = '{not json ' . self::fmt($sub);
        if ($r(0.001)) $json = '[]';

        $provinces = self::provinces();
        $waybill = 'JT' . str_pad((string) (700000000 + $id), 12, '0', STR_PAD_LEFT);
        if ($r(0.002)) $waybill = mt_rand(0, 1) ? '' : '   ';

        $row = [
            'submission_time'    => self::fmt($sub),
            'waybill_number'     => $waybill,
            'receiver'           => 'Receiver ' . mt_rand(1000, 99999),
            'receiver_cellphone' => '09' . mt_rand(100000000, 999999999),
            'sender'             => self::shop(mt_rand(1, self::SHOPS)) . ($r(0.01) ? ' ' : ''),
            'item_name'          => self::item(mt_rand(1, self::ITEMS)),
            'cod'                => (string) (mt_rand(299, 1999)) . '.00',
            'remarks'            => null,
            'status'             => $status,
            'signingtime'        => $signing !== null ? self::fmt($signing) : null,
            'status_logs'        => $json,
            'province'           => $provinces[mt_rand(0, count($provinces) - 1)],
            'city'               => 'City ' . mt_rand(1, 400),
            'barangay'           => 'Barangay ' . mt_rand(1, 3000),
            'address'            => 'Blk ' . mt_rand(1, 99) . ' Lot ' . mt_rand(1, 60) . ' Some Street, Some Subdivision, Barangay ' . mt_rand(1, 3000),
            'created_at'         => self::fmt($sub + 3600),
            'updated_at'         => self::fmt(min($this->nowTs, $sub + 86400 * 3)),
        ];
        if ($r(0.001)) $row['status_logs'] = null;

        return $withId ? ['id' => $id] + $row : $row;
    }

    /** The from_jnts columns this fixture fills (besides id). */
    public static function columns(): array
    {
        return ['submission_time', 'waybill_number', 'receiver', 'receiver_cellphone', 'sender', 'item_name', 'cod', 'remarks',
                'status', 'signingtime', 'status_logs', 'province', 'city', 'barangay', 'address', 'created_at', 'updated_at'];
    }
}
