<?php

namespace Tests\Feature\SiteRead;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 354, case 354.5: paging a day of Replies (0, 100, 101, 250 rows), the Manila day edges as the column stores
 * them, rows added while paging, statuses, dates, unknown parameters and every kind of bad cursor.
 */
class SiteReadRepliesTest extends SiteReadTestCase
{
    /** Walks every page; returns all rows and the number of pages. */
    private function walk(string $query, array $o = []): array
    {
        $rows = [];
        $pages = 0;
        $cursor = null;
        do {
            $data = $this->okData($this->read('replies', $query . ($cursor !== null ? '&cursor=' . rawurlencode($cursor) : ''), $o));
            $this->assertSame(['rows', 'next'], array_keys($data));
            $this->assertLessThanOrEqual(100, count($data['rows']));
            $rows = array_merge($rows, $data['rows']);
            $cursor = $data['next'];
            $pages++;
        } while ($cursor !== null && $pages < 10);

        return [$rows, $pages];
    }

    private function seedDay(int $n, string $day = '2026-12-05'): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $this->reply(['sent_at' => $day . ' ' . sprintf('%02d:%02d:%02d', intdiv($i, 3600) % 24, intdiv($i, 60) % 60, $i % 60),
                'content' => json_encode([['type' => 'text', 'text' => 'row ' . $i]])]);
        }

        return $ids;
    }

    #[DataProvider('sites')]
    public function test_354_5_days_of_0_100_101_and_250_rows_page_without_repeats_or_gaps(string $site): void
    {
        $this->onSite($site);
        $this->page('Page Uno', '1001');
        foreach (['2026-12-01' => 0, '2026-12-02' => 100, '2026-12-03' => 101, '2026-12-04' => 250] as $day => $n) {
            $this->seedDay($n, $day);
            [$rows, $pages] = $this->walk('date=' . $day);
            $this->assertCount($n, $rows, $day);
            $this->assertSame(max(1, (int) ceil($n / 100)), $pages, $day);
            $texts = array_column($rows, 'text');
            $this->assertSame($n, count(array_unique($texts)), 'no row twice');
            // Newest id first: the last seeded row comes first.
            if ($n > 0) $this->assertSame('row ' . ($n - 1), $texts[0]);
        }
    }

    #[DataProvider('sites')]
    public function test_354_5_rows_at_manila_midnight_belong_to_their_own_day(string $site): void
    {
        $this->onSite($site);
        // sent_at is stored in Manila wall time (config app.timezone = Asia/Manila), as BotcakeOutbox writes now().
        $this->assertSame('Asia/Manila', config('app.timezone'));
        $this->reply(['sent_at' => '2026-12-01 23:59:59', 'content' => json_encode([['type' => 'text', 'text' => 'last second']])]);
        $this->reply(['sent_at' => '2026-12-02 00:00:00', 'content' => json_encode([['type' => 'text', 'text' => 'first second']])]);
        $d1 = $this->okData($this->read('replies', 'date=2026-12-01'))['rows'];
        $d2 = $this->okData($this->read('replies', 'date=2026-12-02'))['rows'];
        $this->assertSame(['last second'], array_column($d1, 'text'));
        $this->assertSame('2026-12-01T23:59:59+08:00', $d1[0]['time']);
        $this->assertSame(['first second'], array_column($d2, 'text'));
        $this->assertSame('2026-12-02T00:00:00+08:00', $d2[0]['time']);
    }

    #[DataProvider('sites')]
    public function test_354_5_rows_added_while_paging_never_appear(string $site): void
    {
        $this->onSite($site);
        $this->seedDay(150);
        $first = $this->okData($this->read('replies', 'date=2026-12-05'));
        // New rows of the same day arrive (higher ids) before the next page is read.
        $this->seedDay(5);
        $second = $this->okData($this->read('replies', 'date=2026-12-05&cursor=' . rawurlencode($first['next'])));
        $this->assertCount(50, $second['rows']);
        $this->assertNull($second['next']);
        $this->assertSame('row 49', $second['rows'][0]['text']);
    }

    #[DataProvider('sites')]
    public function test_354_5_each_status_filters_and_partial_rows_are_listed_without_a_filter(string $site): void
    {
        $this->onSite($site);
        foreach (['sent', 'failed', 'skipped', 'partial'] as $status) $this->reply(['status' => $status, 'content' => json_encode([['type' => 'text', 'text' => $status]])]);
        foreach (['sent', 'failed', 'skipped'] as $status) {
            $rows = $this->okData($this->read('replies', 'date=2026-12-05&status=' . $status))['rows'];
            $this->assertSame([$status], array_column($rows, 'status'));
        }
        $all = $this->okData($this->read('replies', 'date=2026-12-05'))['rows'];
        $this->assertSame(['partial', 'skipped', 'failed', 'sent'], array_column($all, 'status'));
    }

    #[DataProvider('sites')]
    public function test_354_5_invalid_input_gets_422_with_no_read(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        DB::enableQueryLog();
        foreach (['', 'date=', 'date=2026-12-06', 'date=2099-01-01', 'date=2026-02-30', 'date=2026-13-01', 'date=26-12-05', 'date=2026-12-5', 'date=2026-12-05T00:00',
            'date=%202026-12-05', 'date=2026-12-05&status=', 'date=2026-12-05&status=SENT', 'date=2026-12-05&status=partial', 'date=2026-12-05&status=sent,failed',
            'date=2026-12-05&page_id=1001', 'date=2026-12-05&q=x', 'date=2026-12-05&kind=comments', 'date=2026-12-05&cursor=', 'date=2026-12-05&cursor=abc',
            'date=2026-12-05&detail=1'] as $q) {
            DB::flushQueryLog();
            $this->assertError($this->read('replies', $q), 422, 'filters');
            $this->assertSame([], array_filter(DB::getQueryLog(), fn ($x) => str_contains($x['query'], 'chatbot_replies')), $q);
        }
        // Today (Manila) is allowed, even at 00:30 Manila while UTC is still the day before.
        $this->travelTo(\Carbon\Carbon::parse('2026-12-06 00:30:00', 'Asia/Manila'));
        $this->read('replies', 'date=2026-12-06')->assertOk();
    }

    #[DataProvider('sites')]
    public function test_354_5_changed_expired_and_mismatched_cursors_get_422(string $site): void
    {
        $this->onSite($site);
        $this->actors('forbeast:42,forbeast:43,incepxionbot:42');
        $this->seedDay(150);
        foreach (['sent', 'failed'] as $s) $this->reply(['status' => $s]);
        $q = 'date=2026-12-05&status=sent';
        $next = $this->okData($this->read('replies', $q))['next'];
        $this->assertNotNull($next);
        $this->read('replies', $q . '&cursor=' . rawurlencode($next))->assertOk();
        [$payload, $mac] = explode('.', $next);
        $json = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $forge = function (array $change) use ($json, $mac) {
            $p = rtrim(strtr(base64_encode(json_encode(array_replace($json, $change))), '+/', '-_'), '=');

            return $p . '.' . $mac;
        };
        $bad = [
            'changed mac' => $payload . '.' . str_repeat('0', 64),
            'changed upper' => $forge(['u' => $json['u'] + 100]),
            'changed last' => $forge(['l' => $json['l'] - 10]),
            'extended expiry' => $forge(['e' => $json['e'] + 600]),
            'truncated' => substr($next, 0, -1),
        ];
        foreach ($bad as $why => $cursor) $this->assertError($this->read('replies', $q . '&cursor=' . rawurlencode($cursor)), 422, 'filters');
        // Another date, status, actor, gateway or site than the cursor was given for.
        $this->assertError($this->read('replies', 'date=2026-12-04&status=sent&cursor=' . rawurlencode($next)), 422, 'filters');
        $this->assertError($this->read('replies', 'date=2026-12-05&status=failed&cursor=' . rawurlencode($next)), 422, 'filters');
        $this->assertError($this->read('replies', 'date=2026-12-05&cursor=' . rawurlencode($next)), 422, 'filters');
        $this->assertError($this->read('replies', $q . '&cursor=' . rawurlencode($next), ['actor' => '43']), 422, 'filters');
        $this->assertError($this->read('replies', $q . '&cursor=' . rawurlencode($next), ['secret' => self::OTHER_SECRET]), 422, 'filters');
        $this->onSite($site === 'likha' ? 'incepxion' : 'likha');
        $this->assertError($this->read('replies', $q . '&cursor=' . rawurlencode($next)), 422, 'filters');
        $this->onSite($site);
        // Expired after 15 minutes.
        $this->travel(15)->minutes();
        $this->assertError($this->read('replies', $q . '&cursor=' . rawurlencode($next)), 422, 'filters');
    }
}
