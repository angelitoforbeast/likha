<?php

namespace Tests\Feature\Jnt;

/**
 * Spec 357: made-up from_jnts rows for the /jnt_rts same-output tests (SQLite in the suite, MySQL in RtsPerfTest).
 * Every status bucket alone and in pairs, rts_reason set, blank and spaces only, NULL and blank sender / item_name /
 * cod in mixed case and with padding, rows on both edges of a range and one second outside, a NULL submission_time,
 * and one group of 350 rows so the projection's 300-shipment cut-off falls inside a group.
 *
 * Every row has its own second, so the order in which groups are first met is the same whichever index the range is
 * read through (see the result: groups first met in the same second may be listed in another order).
 */
final class RtsFixture
{
    public const STATUSES = [
        'Delivered', 'delivered', 'DELIVERED', 'Undelivered', 'Out for delivery', 'Returned', 'Return to sender', 'For Return',
        'RTS', 'rts initiated', 'In Transit', 'Problematic Processing', 'PROBLEM', 'Detained', 'detain at hub',
        'Delivered after problem', 'Returned - Detained', 'Problematic RTS', null, '', '  ',
    ];

    public const REASONS = [null, '', '   ', 'Refused', ' wrong address ', null, null];

    public const SENDERS = ['Shop A', 'shop a', ' Shop A', 'Shop A  ', 'Beta Mart', null, '', '  '];

    public const ITEMS = ['1 x Lamp', '1 X LAMP', '2 x Soap', null, '', 'ITEM 1'];

    public const CODS = ['499', '499.00', '899', null, '', ' 499'];

    /** The ranges the tests compare, [from, to]: two months, one month, a day, an empty day, the edges, reversed. */
    public const RANGES = [
        ['2026-10-01', '2026-11-30'],
        ['2026-11-01', '2026-11-30'],
        ['2026-11-15', '2026-11-15'],
        ['2026-12-05', '2026-12-05'],
        ['2026-10-31', '2026-11-01'],
        ['2026-11-30', '2026-11-01'],
    ];

    /** @return list<array{submission_time: ?string, sender: ?string, item_name: ?string, cod: ?string, status: ?string, rts_reason: ?string}> */
    public static function rows(): array
    {
        $rows = [];
        $add = function (?string $at, ?string $sender, ?string $item, ?string $cod, ?string $status, ?string $reason = null) use (&$rows) {
            $rows[] = ['submission_time' => $at, 'sender' => $sender, 'item_name' => $item, 'cod' => $cod, 'status' => $status, 'rts_reason' => $reason];
        };

        // Each bucket alone, with its own group so its counts show directly.
        $alone = [
            ['Return to sender', null], ['RTS', null], ['In Transit', 'Refused'], ['In Transit', '   '], ['Delivered', 'Refused'],
            ['Returned', 'Refused'], ['Delivered', null], ['Problematic Processing', null], ['Detained', null],
            [null, 'Refused'], ['', 'Refused'], ['Delivered after problem', null], ['Problematic RTS', 'x'],
        ];
        foreach ($alone as $i => [$status, $reason]) {
            $add(sprintf('2026-11-10 08:%02d:00', $i), 'Alone ' . $i, 'Item ' . $i, '100', $status, $reason);
        }

        // The edges of 2026-11-01 .. 2026-11-30, one second outside each, and the edges of single days.
        $add('2026-11-01 00:00:00', 'Edge', 'E', '1', 'Delivered');
        $add('2026-11-30 23:59:59', 'Edge', 'E', '1', 'RTS');
        $add('2026-10-31 23:59:59', 'Edge', 'E', '1', 'Problematic Processing');
        $add('2026-12-01 00:00:00', 'Edge', 'E', '1', 'Detained');
        $add('2026-11-15 00:00:00', 'Edge', 'E', '1', 'Returned');
        $add('2026-11-15 23:59:59', 'Edge', 'E', '1', 'In Transit', 'Refused');
        $add(null, 'Edge', 'E', '1', 'Delivered');

        // One group bigger than the projection's 300 cut-off, early in the range.
        for ($i = 0; $i < 350; $i++) {
            $add(date('Y-m-d H:i:s', strtotime('2026-10-02 00:00:02') + $i * 13), 'Big Shop', '1 x Big', '999',
                self::STATUSES[$i % count(self::STATUSES)], self::REASONS[$i % count(self::REASONS)]);
        }

        // 3,000 rows mixing everything, one every 1,747 s from 2026-10-01 (to about 2026-11-30).
        $t0 = strtotime('2026-10-01 00:00:07');
        for ($i = 0; $i < 3000; $i++) {
            $add(date('Y-m-d H:i:s', $t0 + $i * 1747),
                self::SENDERS[($i * 5) % count(self::SENDERS)],
                self::ITEMS[intdiv($i, 3) % count(self::ITEMS)],
                self::CODS[intdiv($i, 7) % count(self::CODS)],
                self::STATUSES[($i * 11) % count(self::STATUSES)],
                self::REASONS[intdiv($i, 2) % count(self::REASONS)]);
        }

        return $rows;
    }
}
