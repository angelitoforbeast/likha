<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SnapshotRecords;
use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Spec 334, S-334.9, the server: a snapshot is kept for good. It can be saved for 10 minutes from a complete answer
 * that is fresh, or whose changed days were all read by one finished update ("newer"), also when newer orders come
 * meanwhile, and only with the rows, range and filters of that answer. The server knows all of this from its own
 * records; what the browser says about its rows or its update doesn't count.
 */
class SnapshotUpToDateTest extends SavedDaysTestCase
{
    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2026_05_21_130000_create_owner_private_snapshots_table.php',
            'database/migrations/2026_05_27_140000_add_partial_date_to_owner_private_snapshots.php',
        ]);
    }

    /** What the page sends for an answer: its rows went through JSON in the browser. */
    private function body(TestResponse $res, array $change = []): array
    {
        $j = json_decode($res->getContent(), true);

        return array_replace_recursive([
            'start_date' => $j['start_date'], 'end_date' => $j['end_date'], 'partial_date' => $j['partial_date'], 'view_as' => $j['view_as'],
            'rows_count' => count($j['rows']), 'skipped_count' => $j['skipped_count'], 'snapshot' => $j['update']['snapshot']['id'] ?? '',
            'payload' => ['start_date' => $j['start_date'], 'end_date' => $j['end_date'], 'view_as' => $j['view_as'], 'cols' => [], 'rows' => $j['rows']],
        ], $change);
    }

    private function save(array $body): TestResponse
    {
        return $this->postJson('/owner/private/snapshots', $body);
    }

    private function assertRefused(array $body, string $why, string $what = ''): void
    {
        $before = DB::table('owner_private_snapshots')->count();
        $res = $this->save($body);
        $this->assertSame(422, $res->getStatusCode(), $what);
        $this->assertSame('Snapshot not saved. ' . $why, $res->json('message'), $what);
        $this->assertSame($before, DB::table('owner_private_snapshots')->count(), $what);
    }

    private const EXPIRED = 'These numbers can no longer be saved: that works for 10 minutes after they came. Press "Load again", and save when the button is on.';
    private const OTHER = 'These are not the numbers that were loaded. Press "Load again", and save when the button is on.';
    private const NEWER = 'Newer changes came afterwards';

    private function payload(): array
    {
        return json_decode(DB::table('owner_private_snapshots')->orderByDesc('id')->value('payload'), true);
    }

    public function test_S_334_9_1_a_fresh_answer_can_be_saved_for_ten_minutes_also_when_newer_orders_come(): void
    {
        $query = $this->ready('ceo-30-today');
        $res = $this->open($query)->assertOk();
        $u = $res->json('update');
        $this->assertSame('fresh', $u['state']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $u['snapshot']['id']);
        $this->assertSame(['10:10', 600], [$u['snapshot']['until'], $u['snapshot']['seconds']]);

        // New orders come, today is marked and gets too old, and another page has read it again.
        $this->addTodayOrders();
        SummaryDays::ordersChanged([self::TODAY]);
        $this->later(5);
        (new SummaryDays())->load(['orders' => [self::TODAY]], 60.0, PHP_INT_MAX);
        $body = $this->body($res);
        $saved = null;
        $this->assertSame([], $this->heavy(function () use (&$saved, $body) { $saved = $this->save($body); }));
        $saved->assertOk()->assertJson(['ok' => true]);
        $this->assertSame([], SummaryDays::wanted(), 'a save asks for no reads');

        // The stored rows are exactly the sent ones, and the snapshot has and shows their time.
        $payload = $this->payload();
        $record = Cache::get('owner_private:snapshot:' . \App\Models\User::where('email', 'ceo-view@example.test')->value('id'))[$u['snapshot']['id']];
        $this->assertSame($res->json('rows'), json_decode($payload['rows_json'], true), 'every digit and key');
        $this->assertSame($record['rows'], SnapshotRecords::hash(json_decode($payload['rows_json'], true)), 'the hashed ones');
        $this->assertEqualsWithDelta($res->json('rows'), $payload['rows'], 1e-9, 'also for the code before this, in a json column');
        $this->assertEquals(['updated_at' => '2026-11-29 10:00', 'sent_at' => '2026-11-29 10:00'], $payload['update']);
        $this->assertSame([153, 'ceo'], [array_sum(array_map('count', $record['days'])), $record['view']['view_as']], 'each day\'s ticket and time');
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $this->withoutVite()->get('/owner/private/snapshots/' . $saved->json('id'))->assertOk()
            ->assertSee('Numbers as of')->assertSee('2026-11-29 10:00')
            ->assertViewHas('payload', fn (array $p) => $p['rows'] === $res->json('rows'));

        $this->later(4, 59);
        $this->save($body)->assertOk();
        $this->warm();
        $this->assertNotNull($this->open(['start_date' => self::START, 'end_date' => self::START])->assertOk()->json('update.snapshot'), 'a newer answer of the same user');
        $this->later(0, 2);
        $this->assertRefused($body, self::EXPIRED, 'after 10 minutes, also when a newer answer has a record');
    }

    public function test_S_334_9_2_only_the_rows_range_filters_and_user_of_the_answer_are_saved(): void
    {
        $query = $this->ready('ceo-7');
        $res = $this->open($query)->assertOk();
        $rows = $res->json('rows');
        $this->assertGreaterThan(1, count($rows));
        $with = function (callable $change) use ($res): array {
            $body = $this->body($res);
            $change($body['payload']['rows']);

            return $body;
        };
        foreach ([
            'another id'         => [$this->body($res, ['snapshot' => str_repeat('a', 40)]), self::EXPIRED],
            'a list as id'       => [$this->body($res, ['snapshot' => ['x']]), self::EXPIRED],
            'an old tab'         => [array_diff_key($this->body($res), ['snapshot' => 1]) + ['update' => ['state' => 'fresh', 'since' => '9999999999999999']], 'Reload this page first, then save again.'],
            'another start'      => [$this->body($res, ['start_date' => '2026-11-21']), self::OTHER],
            'another end'        => [$this->body($res, ['end_date' => '2026-11-27']), self::OTHER],
            'a partial date'     => [$this->body($res, ['partial_date' => self::TODAY]), self::OTHER],
            'another view'       => [$this->body($res, ['view_as' => 'marketing']), self::OTHER],
            'a changed number'   => [$with(function (&$r) { $r[0]['orders']++; }), self::OTHER],
            'a changed text'     => [$with(function (&$r) { $r[0]['action_comment'] = 'a note saved on the page'; }), self::OTHER],
            'a space more'       => [$with(function (&$r) { $r[0]['page_name'] .= ' '; }), self::OTHER],
            'a number as a text' => [$with(function (&$r) { $r[0]['orders'] = (string) $r[0]['orders']; }), self::OTHER],
            'null as a zero'     => [$with(function (&$r) { $r[0]['item_alias'] = 0; }), self::OTHER],
            'one more field'     => [$with(function (&$r) { $r[0]['_actionOpen'] = true; }), self::OTHER],
            'one row less'       => [$with(function (&$r) { array_pop($r); }), self::OTHER],
            'another order'      => [$with(function (&$r) { $r = array_reverse($r); }), self::OTHER],
            'no rows'            => [$with(function (&$r) { $r = []; }), self::OTHER],
        ] as $what => [$body, $why]) {
            $this->assertRefused($body, $why, $what);
        }
        $noRows = $this->body($res);
        unset($noRows['payload']['rows']);
        $this->assertRefused($noRows, self::OTHER, 'no rows at all');

        // Another CEO can't use it. (The record is this user's.)
        $body = $this->body($res);
        $this->actingAs($this->user('CEO', 'another-ceo@example.test'));
        $this->assertRefused($body, self::EXPIRED, 'another user');
        // Only the CEO saves, as before, and nobody else gets an id.
        $other = $this->open($query, 'Marketing')->assertOk();
        $this->assertSame(['fresh', null], [$other->json('update.state'), $other->json('update.snapshot')]);
        $this->save($body)->assertNotFound();
        $this->assertSame(0, DB::table('owner_private_snapshots')->count());
    }

    public function test_S_334_9_2_spaces_empty_texts_and_whole_numbers_stay_as_they_were_sent(): void
    {
        DB::table('page_item_settings')->where('page_name', 'Pahina Beta')->update(['comment' => '  two spaces on both sides  ']);
        $query = $this->ready('ceo-7');
        DB::table('page_item_settings')->where('page_name', 'Pahina Beta')->update(['comment' => '  two spaces on both sides  ']);
        $res = $this->open($query)->assertOk();
        $beta = array_column($res->json('rows'), null, 'page_key')['pahina beta'];
        $this->assertSame('  two spaces on both sides  ', $beta['rts_comment'], 'the case needs a text that the request middleware would change');
        $this->save($this->body($res))->assertOk();
        $this->assertSame($res->json('rows'), json_decode($this->payload()['rows_json'], true));

        // A browser writes 1500 for 1500.0, 1000000000000000 for 1.0e+15 and 0 for -0.0, and orders number keys first.
        $hash = fn (array $rows) => SnapshotRecords::hash($rows);
        $this->assertSame($hash([['a' => 1.0e15]]), $hash([['a' => 1000000000000000]]));
        $this->assertSame($hash([['a' => 1500.0, 'b' => -0.0, 'c' => ['x' => 1, '2' => 0.1]]]), $hash([['b' => 0, 'a' => 1500, 'c' => ['2' => 0.1, 'x' => 1]]]));
        foreach ([[['a' => 1500.5]], [['a' => '1500']], [['a' => 1501]], [['a' => true]], [['a' => null]], [['b' => 1500]], [['a' => [1500]]], [['a' => 1500], []], ['a' => 1500]] as $other) {
            $this->assertNotSame($hash([['a' => 1500]]), $hash($other));
        }
    }

    public function test_S_334_9_3_the_snapshot_keeps_the_records_range_and_time_not_the_browsers(): void
    {
        $query = $this->ready('ceo-7');
        $res = $this->open($query)->assertOk();
        $this->later(3);
        $this->save($this->body($res, ['rows_count' => 999, 'payload' => [
            'start_date' => '2020-01-01', 'end_date' => '2020-01-02', 'partial_date' => '2020-01-03', 'view_as' => 'marketing',
            'update' => ['state' => 'fresh', 'updated_at' => '2030-01-01 00:00'],
        ]]))->assertOk();
        $p = $this->payload();
        $this->assertSame(['2026-11-22', self::END, null, 'ceo'], [$p['start_date'], $p['end_date'], $p['partial_date'], $p['view_as']]);
        $this->assertEquals(['updated_at' => '2026-11-29 10:00', 'sent_at' => '2026-11-29 10:00'], $p['update']);
        $row = DB::table('owner_private_snapshots')->first();
        $this->assertSame([count($res->json('rows')), null], [(int) $row->rows_count, $row->partial_date]);
    }

    public function test_S_334_9_3_a_snapshot_from_before_still_shows_its_rows(): void
    {
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $this->actingAs($this->user('CEO', 'ceo-view@example.test'));
        $rows = [['page_name' => 'Pahina Alpha', 'orders' => 3]];
        foreach ([[], ['rows_json' => 'cut off'], ['rows_json' => null]] as $extra) {
            $id = DB::table('owner_private_snapshots')->insertGetId([
                'snapshot_at' => now(), 'start_date' => self::END, 'end_date' => self::END, 'payload' => json_encode(['rows' => $rows] + $extra),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->withoutVite()->get("/owner/private/snapshots/$id")->assertOk()->assertSee('Pahina Alpha')->assertDontSee('Numbers as of');
        }
    }

    public function test_S_334_9_4_old_updating_newer_failed_and_incomplete_answers_get_no_id(): void
    {
        $query = $this->ready('ceo-7');
        $none = function (TestResponse $res, string $state) {
            $this->assertSame($state, $res->json('update.state'));
            $this->assertNull($res->json('update.snapshot'), $state);
        };
        SummaryDays::adsChanged(['2026-11-25']);
        $res = $this->open($query)->assertOk();
        $none($res, 'updating');
        $this->assertRefused($this->body($res), self::EXPIRED);
        $none($this->poll($query, $res->json('update.since'))->assertStatus(202), 'updating');
        $this->warm();
        SummaryDays::adsChanged(['2026-11-25']);
        // (A "newer" answer whose changed days were all read by its update has one: S-334.9.7.)
        SummaryDays::adsChanged(['2026-11-24']);
        $none($this->poll($query, $res->json('update.since'))->assertOk(), 'newer');
        $this->open($query);
        $this->warm();
        $this->later(16);
        $none($this->open($query)->assertOk(), 'updating');
        $this->warm();

        config(['owner_private.inline_seconds' => 0]);
        Cache::forget(self::entryKey('ads', '2026-11-25'));
        $none($this->open($query)->assertStatus(202), 'updating');
        config(['owner_private.inline_seconds' => 600]);
        $down = true;
        $this->failing('from_jnts', $down);
        Cache::forget(self::entryKey('jnt', '2026-11-10'));
        $none($this->open($query)->assertOk(), 'failed');
        // A tab that can't send the id gets none.
        $down = false;
        $this->open($query)->assertOk();
        $this->assertNull($this->summary('CEO', $query)->assertOk()->json('update.snapshot'));
    }

    public function test_S_334_9_4_each_user_has_the_five_newest_and_a_lost_one_is_refused(): void
    {
        $query = $this->ready('ceo-1');
        $answers = [];
        for ($i = 0; $i < 7; $i++) {
            $answers[] = $this->body($this->open($query)->assertOk());
            $this->later(0, 1);
        }
        $this->assertCount(7, array_unique(array_column($answers, 'snapshot')));
        foreach ($answers as $i => $body) {
            if ($i < 2) $this->assertRefused($body, self::EXPIRED, "answer $i");
            else $this->save($body)->assertOk();
        }
        // Another user's answers don't take this user's place.
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs(\App\Models\User::where('email', 'ceo2@example.test')->first() ?? $this->user('CEO', 'ceo2@example.test'));
            $this->getJson('/owner/private/item-summary?' . http_build_query($query + ['async' => 1, 'saved' => 1]))->assertOk();
        }
        $this->open($query);   // the first user again
        $this->save($answers[6])->assertOk();

        Cache::flush();
        $this->assertRefused($answers[6], self::EXPIRED, 'the cache was lost');
    }

    public function test_S_334_9_4_without_a_record_the_numbers_still_show(): void
    {
        $query = $this->ready('ceo-1');
        $held = Cache::lock('owner_private:snapshot:' . \App\Models\User::where('email', 'ceo-view@example.test')->value('id') . ':lock', 60);
        $this->assertTrue($held->get());
        $res = null;
        $warned = $this->warnings(function () use (&$res, $query) { $res = $this->open($query); });
        $held->release();
        $this->assertSame(['fresh', null], [$res->assertOk()->json('update.state'), $res->json('update.snapshot')]);
        $this->assertNotEmpty($res->json('rows'));
        $this->assertCount(1, $warned);
        $this->assertNotNull($this->open($query)->json('update.snapshot'));
    }

    /** Every day of the view is saved, then today's orders change; returns the query and the id of the open's update. */
    private function changedToday(): array
    {
        $query = $this->ready('ceo-30-today');
        $this->later(1);
        $this->addTodayOrders();
        SummaryDays::ordersChanged([self::TODAY]);

        return [$query, $this->open($query)->assertOk()->json('update.since')];
    }

    private function assertNewer(TestResponse $res, bool $canSave, string $what = ''): TestResponse
    {
        $this->assertSame('newer', $res->assertOk()->json('update.state'), $what);
        $this->assertSame($canSave, $res->json('update.snapshot') !== null, $what);

        return $res;
    }

    public function test_S_334_9_7_a_newer_answer_can_be_saved_when_its_update_read_every_changed_day(): void
    {
        [$query, $since] = $this->changedToday();
        // Orders come in while the update reads today: after its query, so they aren't in its numbers.
        $this->after('macro_output', function () {
            $this->addTodayOrders();
            SummaryDays::ordersChanged([self::TODAY]);
        });
        $this->warm();
        $res = $this->assertNewer($this->poll($query, $since), true);
        $this->assertSame(['10:11', 600], [$res->json('update.snapshot.until'), $res->json('update.snapshot.seconds')]);
        $this->assertSame('2026-11-29 10:01', $res->json('update.as_of'));

        // The same record and checks as for a fresh answer.
        $changed = $this->body($res);
        $changed['payload']['rows'][0]['orders']++;
        $this->assertRefused($changed, self::OTHER, 'changed rows');
        $this->assertRefused($this->body($res, ['partial_date' => self::END]), self::OTHER, 'another 1D date');
        $saved = $this->save($this->body($res))->assertOk();
        $payload = $this->payload();
        $this->assertSame($res->json('rows'), json_decode($payload['rows_json'], true));
        // The oldest time is that of the past days, which nothing has changed.
        $this->assertEquals(['updated_at' => '2026-11-29 10:00', 'sent_at' => '2026-11-29 10:01', 'note' => self::NEWER], $payload['update']);
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $this->withoutVite()->get('/owner/private/snapshots/' . $saved->json('id'))->assertOk()->assertSee('2026-11-29 10:00')->assertSee(self::NEWER);
        $this->later(10, 1);
        $this->assertRefused($this->body($res), self::EXPIRED, 'after 10 minutes');
    }

    public function test_S_334_9_7_a_newer_answer_with_a_changed_day_that_its_update_did_not_read_is_refused(): void
    {
        [$query, $since] = $this->changedToday();
        $this->warm();
        SummaryDays::adsChanged(['2026-11-05']);
        $this->assertNewer($this->poll($query, $since), false);
        // Also together with a day that it read.
        SummaryDays::ordersChanged([self::TODAY]);
        $this->assertNewer($this->poll($query, $since), false);

        // "Load again" starts one light update that reads exactly the changed days (and today's ads, too old soon).
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->assertStringContainsString(': 3 read, 0 missing', $this->warm()[0]);
        SummaryDays::ordersChanged([self::TODAY]);
        $this->save($this->body($this->assertNewer($this->poll($query, $since), true)))->assertOk();
    }

    public function test_S_334_9_7_rows_of_two_updates_are_never_saved_together(): void
    {
        [$query, $first] = $this->changedToday();
        $this->warm();
        // The first update is over. Orders and ads change, and a second update has read only the orders again (they
        // have already changed once more). Its rows would be the second update's orders with the first one's ads.
        SummaryDays::touch(['orders', 'ads'], [self::TODAY]);
        $second = $this->open($query)->assertOk()->json('update.since');
        (new SummaryDays())->load(['orders' => [self::TODAY]], 60.0, SummaryDays::ticketOf($second));
        SummaryDays::touch(['orders'], [self::TODAY]);
        $this->assertNewer($this->poll($query, $first), false, 'a tab that was hidden asks about its first update');
        $this->assertSame('updating', $this->poll($query, $second)->assertStatus(202)->json('update.state'));
        // The same when the orders are current: today's ads are still the first update's.
        (new SummaryDays())->load(['orders' => [self::TODAY]], 60.0, PHP_INT_MAX);
        $this->assertNewer($this->poll($query, $first), false, 'current orders of another read');

        // Another range reads a past day of this one again after the update was over.
        $third = $this->open($query)->assertOk()->json('update.since');
        $this->warm();
        SummaryDays::touch(['orders'], [self::TODAY]);
        $this->assertNewer($this->poll($query, $third), true);
        SummaryDays::adsChanged(['2026-11-25']);
        (new SummaryDays())->load(['ads' => ['2026-11-25']], 60.0, PHP_INT_MAX);
        $this->assertNewer($this->poll($query, $third), false, 'a current day that another update read later');
    }

    public function test_S_334_9_7_the_browsers_update_id_is_no_proof(): void
    {
        [$query, $since] = $this->changedToday();
        $this->warm();
        SummaryDays::adsChanged(['2026-11-05']);   // not read by that update
        foreach (['1', '1.', '1.AAAA', explode('.', $since)[0]] as $id) {
            $res = $this->poll($query, $id);
            if ($res->getStatusCode() === 200) $this->assertNull($res->json('update.snapshot'), $id);
        }

        // A made-up id gets into the background's list: its update reads only a day that is missing, and nothing that
        // was changed before. What other updates have read earlier doesn't become its own.
        Cache::forget('owner_private:days:wanted');
        Cache::forget(self::entryKey('ads', '2026-11-20'));
        config(['owner_private.inline_seconds' => 0]);
        $this->poll($query, '1.')->assertStatus(202);
        $this->assertStringStartsWith('1.', array_values(SummaryDays::wanted())[0]['since']);
        $this->warm();
        $res = $this->poll($query, '1.')->assertOk();
        $this->assertNewer($res, false, 'a made-up id');
        // An id above every ticket never ends.
        $this->assertSame(202, $this->poll($query, '999999999999999999')->getStatusCode());
    }

    public function test_S_334_9_7_the_start_of_an_update_is_the_servers(): void
    {
        // An id that is a little too high: a read of others comes in between, before the update's real reads.
        [$query, $since] = $this->changedToday();
        [$ticket, $days] = explode('.', $since);
        Cache::forget('owner_private:days:wanted');
        $high = ($ticket + 1) . '.' . $days;
        $this->poll($query, $high)->assertStatus(202);
        SummaryDays::adsChanged(['2026-11-25']);
        (new SummaryDays())->load(['ads' => ['2026-11-25']], 60.0, PHP_INT_MAX);
        $this->assertSame($ticket + 1, Cache::get(self::entryKey('ads', '2026-11-25'))['n'], 'the case itself');
        $this->warm();
        SummaryDays::ordersChanged([self::TODAY]);
        $this->assertNewer($this->poll($query, $high), false, 'a read of others, and a high id');
    }

    public function test_S_334_9_7_no_newer_answer_is_saved_after_the_age_limit_with_old_groups_or_after_a_failed_part(): void
    {
        [$query, $since] = $this->changedToday();
        $this->warm();
        SummaryDays::ordersChanged([self::TODAY]);
        $this->assertNewer($this->poll($query, $since), true, 'the case itself');
        $this->later(2, 1);
        $this->assertNewer($this->poll($query, $since), false, 'today is over its 120 seconds');

        // The age limit of a past day.
        $since = $this->open($query + ['refresh' => 1])->assertOk()->json('update.since');
        $this->warm();
        SummaryDays::adsChanged(['2026-11-05']);
        $this->assertNewer($this->poll($query, $since), true, 'Refresh has read every day');
        $this->later(1, 59);
        $this->assertNewer($this->poll($query, $since), true);
        $this->later(0, 2);
        $this->assertNewer($this->poll($query, $since), false);

        // After a failed J&T read, also when a later run of the same update could read it.
        $since = $this->open($query + ['refresh' => 1])->assertOk()->json('update.since');
        $down = true;
        $this->failing('from_jnts', $down);
        $this->warm();
        $this->assertSame('failed', $this->poll($query, $since)->assertStatus(202)->json('status'));
        $down = false;
        $this->warm();
        SummaryDays::ordersChanged([self::TODAY]);
        $this->assertNewer($this->poll($query, $since), false, 'a part failed during the update');
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->warm();
        SummaryDays::ordersChanged([self::TODAY]);
        $this->assertNewer($this->poll($query, $since), true, 'the next update is complete');

        // All days have the same old groups, also when one update has read all of them: they can show, but not be
        // saved. With mixed ones there are no rows.
        $since = $this->open($query + ['refresh' => 1])->assertOk()->json('update.since');
        $this->warm();
        DB::table('item_type_mappings')->insert(['item_name' => '1 x Zorblat Lamp', 'item_type' => 'Lamp Family', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNewer($this->poll($query, $since), false, 'old alias groups');
        (new SummaryDays())->load(['orders' => [self::END]], 60.0, PHP_INT_MAX);
        config(['owner_private.inline_seconds' => 0]);
        $res = $this->poll($query, $since)->assertStatus(202);
        $this->assertSame(['calculating', null, null], [$res->json('status'), $res->json('rows'), $res->json('update.snapshot')]);
    }

    public function test_S_334_9_7_on_a_busy_day_every_finished_update_can_be_saved(): void
    {
        $query = ['start_date' => '2026-11-20', 'end_date' => self::TODAY];
        $this->seedDataset();
        $this->open($query)->assertOk();
        Cache::forget('owner_private:days:wanted');
        // An order comes after every read of today, the whole time.
        $on = true;
        DB::listen(function ($q) use (&$on) {
            if (!$on || !$q->bindings || !self::names($q->sql, ['macro_output', 'ads_manager_reports']) || !in_array(self::TODAY, self::dates([[$q->sql, $q->bindings]]), true)) return;
            SummaryDays::touch(['orders', 'ads', 'projection'], [self::TODAY]);
        });
        for ($i = 1; $i <= 4; $i++) {
            $this->later(1);
            SummaryDays::touch(['orders', 'ads', 'projection'], [self::TODAY]);
            $open = null;
            $this->assertSame([], $this->heavy(function () use (&$open, $query) { $open = $this->open($query)->assertOk(); }), 'the open reads nothing');
            $this->assertSame(['updating', null], [$open->json('update.state'), $open->json('update.snapshot')]);
            $line = null;
            $heavy = $this->heavy(function () use (&$line) { $line = $this->warm()[0]; });
            $this->assertStringContainsString(': 3 read, 0 missing', $line, "update $i: today's orders, ads and projection, once each");
            foreach (self::dates($heavy) as $d) $this->assertGreaterThanOrEqual(self::TODAY, $d, "update $i reads only today");
            SummaryDays::ordersChanged([self::TODAY]);
            $res = null;
            $this->assertSame([], $this->heavy(function () use (&$res, $query, $open) { $res = $this->poll($query, $open->json('update.since')); }));
            $this->save($this->body($this->assertNewer($res, true, "update $i")))->assertOk();
            $this->assertSame([], SummaryDays::wanted(), 'nothing more is asked for');
        }
        $this->assertSame(4, DB::table('owner_private_snapshots')->count());
    }

    public function test_S_334_9_7_an_update_in_several_runs_and_one_after_calculating_count_as_one(): void
    {
        // Two runs: the first one ends after some days, and the page's own update goes on in the second one.
        $query = $this->ready('ceo-7');
        $since = $this->open($query + ['refresh' => 1])->assertOk()->json('update.since');
        $reads = 0;
        DB::listen(function ($q) use (&$reads) {
            if ($q->bindings && self::names($q->sql, ['ads_manager_reports']) && !str_contains($q->sql, 'sqlite_master') && ++$reads === 1) usleep(600_000);
        });
        (new SummaryDays())->warm(0.5);
        $this->assertNotSame([], SummaryDays::wanted(), 'not over yet');
        $this->assertSame(202, $this->poll($query, $since)->getStatusCode());
        $this->warm();
        SummaryDays::ordersChanged([self::END]);
        SummaryDays::adsChanged(['2026-11-25']);
        $this->save($this->body($this->assertNewer($this->poll($query, $since), true, 'two runs')))->assertOk();

        // "Calculating…", read by the page's own requests.
        Cache::flush();
        config(['owner_private.inline_seconds' => 0]);
        $asked = $this->open($query)->assertStatus(202)->json('update.since');
        config(['owner_private.inline_seconds' => 600]);
        $this->after('ads_manager_reports', fn () => SummaryDays::ordersChanged([self::END]));
        $this->save($this->body($this->assertNewer($this->open($query + ['asked' => $asked]), true, 'calculated by the request')))->assertOk();
        // That update is over: a later read under the same id belongs to another one.
        Cache::forget(self::entryKey('ads', '2026-11-24'));
        $this->assertNewer($this->open($query + ['asked' => $asked]), false, 'the same id again');
    }

    public function test_S_334_9_7_reads_that_come_after_an_update_is_over_never_join_it(): void
    {
        // The update's first run reads yesterday's ads. Then others read today's orders, so it is over, but its entry
        // is still in the list. Then those ads change (they are from before all that follows).
        $begin = function (): array {
            Cache::flush();
            $query = self::views()['ceo-30-today'][1];
            config(['owner_private.inline_seconds' => 600]);
            $this->open($query)->assertOk();
            Cache::forget('owner_private:days:wanted');
            SummaryDays::adsChanged([self::END]);
            SummaryDays::ordersChanged([self::TODAY]);
            $since = $this->open($query)->assertOk()->json('update.since');
            $slow = true;
            DB::listen(function ($q) use (&$slow) {
                if (!$slow || !$q->bindings || !self::names($q->sql, ['ads_manager_reports']) || str_contains($q->sql, 'sqlite_master')) return;
                $slow = false;
                usleep(600_000);
            });
            (new SummaryDays())->warm(0.5);
            $this->assertCount(1, array_values(SummaryDays::wanted())[0]['reads'], 'the first run');
            (new SummaryDays())->load(['orders' => [self::TODAY]], 60.0, PHP_INT_MAX);
            SummaryDays::adsChanged([self::END]);

            return [$query, $since];
        };
        $this->seedDataset();

        $done = 'owner_private:days:done:' . md5(self::DEFAULT_LABEL . '|' . self::TODAY);

        // An old tab (without saved=1) asks about the same update and reads the changed days: it reads them for itself.
        [$query, $since] = $begin();
        $this->summary('CEO', $query + ['async' => 1, 'asked' => $since])->assertOk();
        $this->assertCount(1, array_values(SummaryDays::wanted())[0]['reads'], 'its reads are not the update\'s');
        $this->assertNull(Cache::get($done), 'and do not end it');
        SummaryDays::ordersChanged([self::TODAY]);
        $this->assertNewer($this->poll($query, $since), false);
        // The next run of the list finds the update over: what it still reads (today's ads, too old soon) doesn't end it.
        [$query, $since] = $begin();
        $this->warm();
        $this->assertNull(Cache::get($done));
        $this->assertNewer($this->poll($query, $since), false);
    }

    public function test_S_334_9_7_an_update_is_kept_once_and_only_when_it_was_short(): void
    {
        $need = ['ads' => ['2026-11-25']];
        $label = 'a range';
        $done = fn () => Cache::get('owner_private:days:done:' . md5($label));
        $loaded = ['missing' => [], 'failed' => false, 'tickets' => [], 'need' => $need, 'start' => ['missing' => $need, 'tickets' => [], 'need' => $need]];
        $entry = function () use ($label, $need): array {
            SummaryDays::want($label, $need, '100.', 100);

            return SummaryDays::wanted()[$label];
        };
        $first = $entry();
        $this->assertTrue(SummaryDays::ran($label, $first, $loaded, [101]));
        $this->assertSame(['from' => 100, 'reads' => [101]], $done());
        // Its entry comes back (two processes wrote the list), and another read under it: the list stays as it was.
        $this->assertTrue(SummaryDays::ran($label, ['reads' => [90]] + $first, $loaded, [150]));
        $this->assertSame(['from' => 100, 'reads' => [101]], $done());

        // A read from before its start: "Calculating…" reads `before` first, and another request can start the update
        // after that. It isn't one of its reads, also not together with later ones.
        Cache::flush();
        $this->assertTrue(SummaryDays::ran($label, $entry(), $loaded, [99, 100]));
        $this->assertNull($done(), 'only reads from before its start');
        $this->assertTrue(SummaryDays::ran($label, $entry(), $loaded, [99, 100, 101]));
        $this->assertSame([101], $done()['reads']);

        // A longer update than 15 minutes has none, and the older list doesn't fit its rows.
        Cache::flush();
        $this->assertNull($done());
        $late = $entry();
        $this->later(15, 1);
        $this->assertTrue(SummaryDays::ran($label, $late, $loaded, [102]));
        $this->assertNull($done());
        Cache::flush();
        $short = $entry();
        $this->later(15);
        $this->assertTrue(SummaryDays::ran($label, $short, $loaded, [103]));
        $this->assertSame([103], $done()['reads']);
        $this->later(15, 1);
        $this->assertNull($done(), 'and the list is gone after another 15 minutes');
    }

    // ── The list of ranges changes while the warm works on the first one ──

    private const FIRST = ['start_date' => '2026-10-30', 'end_date' => '2026-11-05'];
    private const SECOND_LABEL = '2026-11-22|' . self::END;

    private static function second(): array
    {
        return Cache::get('owner_private:days:done:' . md5(self::SECOND_LABEL)) ?? [];
    }

    /**
     * Two ranges are asked for, and the newer one is read first. They only share J&T days (each range has the 60 days to
     * its end), which are saved before and not read here: a read of one of them would stop the save. $between runs
     * during the read of the first one:
     * after the warm has copied the list, and before it takes the second range's lock. Returns what the warm did.
     */
    private function between(callable $between): array
    {
        config(['owner_private.inline_seconds' => 0]);   // the warm reads the first range, not its request
        $this->later(0, 1);
        SummaryDays::adsChanged(['2026-11-02']);
        $this->assertContains($this->open(self::FIRST)->getStatusCode(), [200, 202]);
        $labels = array_keys(SummaryDays::wanted());
        $this->assertSame(['2026-10-30|2026-11-05', self::SECOND_LABEL], $labels, 'the case itself');
        $ran = false;
        $this->after('ads_manager_reports', function () use ($between, &$ran) {
            $ran = true;
            $between();
        });
        $out = (new SummaryDays())->warm(240);
        $this->assertTrue($ran, 'the case itself');

        return $out;
    }

    /** The first range is saved, and the second one says "Calculating…"; returns its query and update. */
    private function calculating(): array
    {
        config(['owner_private.inline_seconds' => 600]);
        $this->open(self::FIRST)->assertOk();
        Cache::forget('owner_private:days:wanted');
        config(['owner_private.inline_seconds' => 0]);
        $query = self::views()['ceo-7'][1];

        return [$query, $this->open($query)->assertStatus(202)->json('update.since')];
    }

    public function test_S_334_9_12_a_web_read_between_the_warms_copy_of_the_list_and_the_lock_still_counts(): void
    {
        $this->seedDataset();
        [$query, $asked] = $this->calculating();
        $web = [];
        $out = $this->between(function () use ($query, $asked, &$web) {
            // A request reads the first days of the second range, then its time is over.
            config(['owner_private.inline_seconds' => 0.5]);
            $slow = true;
            DB::listen(function ($q) use (&$slow) {
                if (!$slow || !$q->bindings || !self::names($q->sql, ['ads_manager_reports']) || str_contains($q->sql, 'sqlite_master')) return;
                $slow = false;
                usleep(600_000);
            });
            $this->open($query + ['asked' => $asked])->assertStatus(202);
            config(['owner_private.inline_seconds' => 0]);
            $web = SummaryDays::wanted()[self::SECOND_LABEL]['reads'];
        });
        $this->assertNotEmpty($web, 'the case itself');
        $this->assertSame(0, $out[self::SECOND_LABEL]['missing']);
        $this->assertSame([], array_diff($web, self::second()['reads']), 'the reads of the request are in the list');
        // A day that the request read, and one that the warm read, change again.
        SummaryDays::ordersChanged([self::END]);
        SummaryDays::touch(['jnt'], [self::END]);
        $this->assertContains(Cache::get(self::entryKey('orders', self::END))['n'], $web, 'the case itself');
        $this->save($this->body($this->assertNewer($this->open($query + ['asked' => $asked]), true)))->assertOk();
        // A day that something else read after the start is still refused.
        SummaryDays::adsChanged(['2026-11-25']);
        (new SummaryDays())->load(['ads' => ['2026-11-25']], 60.0, PHP_INT_MAX);
        $this->assertNewer($this->open($query + ['asked' => $asked]), false);
    }

    public function test_S_334_9_12_the_warm_reads_the_list_again_while_it_holds_the_lock_of_the_range(): void
    {
        $query = $this->ready('ceo-7');
        $this->later(1);
        SummaryDays::ordersChanged([self::END]);
        $this->open($query)->assertOk();
        $held = [];
        $on = true;
        Event::listen(\Illuminate\Cache\Events\CacheHit::class, function ($e) use (&$held, &$on) {
            if (!$on || $e->key !== 'owner_private:days:wanted') return;
            $lock = SummaryDays::lock(self::SECOND_LABEL);
            $free = $lock->get();
            if ($free) $lock->release();
            $held[] = !$free;
        });
        (new SummaryDays())->warm(240);
        $on = false;
        $this->assertSame([false, true], array_slice($held, 0, 2), 'the copy of the list, then the entry under the lock');
    }

    public function test_S_334_9_12_a_new_update_between_the_warms_copy_of_the_list_and_the_lock_is_the_one_that_is_read(): void
    {
        $query = $this->ready('ceo-7');
        $ads = '2026-11-25';
        $begin = function () use ($query): string {
            $this->later(1);
            SummaryDays::ordersChanged([self::END]);

            return $this->open($query)->assertOk()->json('update.since');
        };
        // While the first update waits, another read makes a changed day current. Then a new update begins. $after runs
        // between its start and the warm's lock.
        $run = function (?callable $after = null) use ($query, $ads, $begin): array {
            Cache::forget('owner_private:days:wanted');
            $first = $begin();
            $old = SummaryDays::wanted()[self::SECOND_LABEL];
            $new = null;
            $now = null;
            $out = $this->between(function () use ($query, $ads, $after, &$new, &$now) {
                SummaryDays::adsChanged([$ads]);
                (new SummaryDays())->load(['ads' => [$ads]], 60.0, PHP_INT_MAX);
                SummaryDays::ordersChanged([self::END]);
                $new = $this->open($query)->assertOk()->json('update.since');
                $now = SummaryDays::wanted()[self::SECOND_LABEL];
                if ($after) $after();
            });
            $this->assertGreaterThan(SummaryDays::ticketOf($first), SummaryDays::ticketOf($new), 'the case itself');
            $this->assertNotSame($old['key'], $now['key'], 'the case itself');
            $this->assertIsArray($out[self::SECOND_LABEL]);

            return [$first, $new, $now];
        };

        [$first, $new, $now] = $run();
        $this->assertSame($now['from'], self::second()['from'], 'the start of the new update');
        $this->assertArrayNotHasKey(self::SECOND_LABEL, SummaryDays::wanted(), 'one run has finished it');
        SummaryDays::ordersChanged([self::END]);
        $this->save($this->body($this->assertNewer($this->poll($query, $new), true, 'all of the new update')))->assertOk();
        $this->assertNewer($this->poll($query, $first), true, 'the older tab has the same rows, all of the new update');

        // A day that changes, or that others read, after the new update's start isn't part of it, under either id.
        foreach ([
            'changed, and not read' => fn () => SummaryDays::adsChanged([$ads]),
            'read by others' => function () use ($ads) {
                SummaryDays::adsChanged([$ads]);
                (new SummaryDays())->load(['ads' => [$ads]], 60.0, PHP_INT_MAX);
            },
        ] as $what => $after) {
            [$first, $new] = $run($after);
            SummaryDays::ordersChanged([self::END]);
            foreach ([$first, $new, '1.'] as $id) {
                $res = $this->poll($query, $id);
                if ($res->getStatusCode() === 200) $this->assertNull($res->json('update.snapshot'), "$what, $id");
            }
            $this->assertNewer($this->poll($query, $new), false, $what);
        }
    }

    public function test_S_334_9_12_a_range_whose_update_ended_between_the_warms_copy_of_the_list_and_the_lock_is_left_out(): void
    {
        $query = $this->ready('ceo-7');
        $this->later(1);
        SummaryDays::ordersChanged([self::END]);
        $since = $this->open($query)->assertOk()->json('update.since');
        $done = null;
        $read = null;
        $out = $this->between(function () use (&$done, &$read) {
            // Another run finishes the second range's update. (The first range is locked.) Then days change again.
            $other = (new SummaryDays())->warm(240);
            $this->assertSame('busy', $other['2026-10-30|2026-11-05']);
            $this->assertGreaterThan(0, $other[self::SECOND_LABEL]['computed']);
            $this->assertArrayNotHasKey(self::SECOND_LABEL, SummaryDays::wanted());
            $done = self::second();
            SummaryDays::touch(['orders'], [self::END]);
            $read = Cache::get(self::entryKey('orders', self::END))['n'];
        });
        $this->assertSame(['2026-10-30|2026-11-05'], array_keys($out), 'nothing is done for it');
        $this->assertNotEmpty($done['reads']);
        $this->assertSame([$done, $read], [self::second(), Cache::get(self::entryKey('orders', self::END))['n']]);
        $this->assertArrayNotHasKey(self::SECOND_LABEL, SummaryDays::wanted(), 'and it isn\'t put back');
        $this->assertNewer($this->poll($query, $since), true, 'the update that ended can still be saved');

        // The update is over, but its range is still in the list: a request has read its last day. Its list stays.
        Cache::flush();
        [$query, $asked] = $this->calculating();
        $out = $this->between(function () use ($query, $asked, &$done) {
            config(['owner_private.inline_seconds' => 600]);
            $this->open($query + ['asked' => $asked])->assertOk();
            config(['owner_private.inline_seconds' => 0]);
            $done = self::second();
            SummaryDays::touch(['orders', 'ads'], [self::END]);
        });
        $this->assertSame(0, $out[self::SECOND_LABEL]['computed'] ?? 0, 'nothing is read for it');
        $this->assertNotEmpty($done['reads']);
        $this->assertSame($done, self::second());
        $this->assertNewer($this->open($query + ['asked' => $asked]), true);
    }

    public function test_S_334_9_7_without_the_servers_list_of_reads_nothing_newer_is_saved(): void
    {
        [$query, $since] = $this->changedToday();
        $this->warm();
        SummaryDays::ordersChanged([self::TODAY]);
        Cache::forget('owner_private:days:done:' . md5(self::DEFAULT_LABEL . '|' . self::TODAY));
        $this->assertNewer($this->poll($query, $since), false);

        // Nor when an update was finished by the reads of others.
        SummaryDays::adsChanged(['2026-11-10']);
        $since = $this->open($query)->assertOk()->json('update.since');
        $need = SummaryDays::need(self::START, self::END, self::TODAY);
        (new SummaryDays())->load($need, 60.0, $since);
        $this->warm();
        SummaryDays::ordersChanged([self::TODAY]);
        $this->assertNewer($this->poll($query, $since), false);
    }

    public function test_S_334_9_7_days_read_with_two_sender_mappings_are_never_saved(): void
    {
        $query = $this->ready('ceo-7');
        $since = $this->open($query + ['refresh' => 1])->assertOk()->json('update.since');
        // The mapping changes between two reads of J&T days of one update, so all days are its own reads.
        $this->after('from_jnts', fn () => DB::table('page_sender_mappings')->insert(['PAGE' => 'Pahina Beta', 'SENDER_NAME' => 'Beta Sender']));
        $this->warm();
        $res = $this->assertNewer($this->poll($query, $since), false);
        $this->assertTrue($res->json('update.mixed_mappings'));
    }

    /** The answer as the app sends it, through Node as a browser does it, and back to the real route. */
    private function throughNode(string $answer, array $more): TestResponse
    {
        $probe = new Process(['node', '--version']);
        $probe->run();
        if (!$probe->isSuccessful()) $this->markTestSkipped('node not found');
        $p = new Process(['node', '-e', <<<'JS'
            const { answer, more } = JSON.parse(require('fs').readFileSync(0, 'utf8'));
            const j = JSON.parse(answer);
            const snapRows = JSON.stringify(j.rows);
            process.stdout.write(JSON.stringify({ ...more, payload: { cols: [], rows: JSON.parse(snapRows) } }));
            JS]);
        $p->setInput(json_encode(['answer' => $answer, 'more' => $more], JSON_THROW_ON_ERROR));
        $p->run();
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return $this->call('POST', '/owner/private/snapshots', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_LENGTH' => strlen($p->getOutput()),
        ], $p->getOutput());
    }

    /** @return array<string, array{string}> */
    public static function precisions(): array
    {
        return ['serialize_precision -1 (PHP\'s own default)' => ['-1'], 'serialize_precision 17' => ['17']];
    }

    #[DataProvider('precisions')]
    public function test_S_334_9_10_rows_that_went_through_node_are_the_sent_ones(string $precision): void
    {
        $old = ini_set('serialize_precision', $precision);
        try {
            $values = [
                'minus zero' => -0.0, 'a rounded minus zero' => round(-0.001, 1), '1.0e15' => 1.0e15, '9.0e15' => 9.0e15, '-1.0e15' => -1.0e15, '1.0e20' => 1.0e20, '1.0e22' => 1.0e22,
                'very small' => 1.0e-7, 'smallest' => 5.0e-324, 'very long' => 150.40251572327045, 'a third' => 1 / 3, 'a sum' => 0.1 + 0.2, 'largest' => 1.7976931348623157e308,
                'whole' => 1500.0, 'a whole integer' => 1500, 'a large integer' => 2 ** 53 - 1, 'a large negative integer' => -(2 ** 53 - 1),
                'emoji' => "ok \u{1F44D}\u{1F3FD} \u{1F468}\u{200D}\u{1F469}", 'quotes' => "\"double\" 'single' `back` \\ / </script>", 'lines' => "a\r\nb\nc\td",
                'separators' => "a\u{2028}b\u{2029}c\u{FEFF}", 'control' => "\u{0}\u{1}\u{7F}", 'spaces' => '  two  ', 'empty' => '', 'null' => null, 'yes' => true, 'no' => false,
                'accents' => "\u{00F1} n\u{0303}", 'a list' => [1, 2.5, null, 'x', []], 'an empty object' => new \stdClass(), 'number keys' => ['10' => 'a', '2' => 'b', 'x' => 1, '-1' => 2],
                'order' => ['z' => 1, 'a' => ['y' => 2, 'b' => 3]],
            ];
            $this->actingAs($this->user('CEO', 'ceo-view@example.test'));
            $send = function (array $rows): TestResponse {
                // The same options as the app's answer.
                $answer = response()->json(['rows' => $rows])->getContent();
                $view = ['start' => self::END, 'end' => self::END, 'partial' => null, 'view_as' => 'ceo'];
                $record = SnapshotRecords::add((int) auth()->id(), $view, [], '2026-11-29 10:00', $rows);

                return $this->throughNode($answer, ['start_date' => self::END, 'end_date' => self::END, 'view_as' => 'ceo', 'snapshot' => $record['id']]);
            };
            foreach ($values as $what => $value) {
                $res = $send([['page_name' => 'Pahina Alpha', 'value' => $value]]);
                $this->assertSame(200, $res->getStatusCode(), $what . ': ' . $res->getContent());
            }
            $send([$values, array_reverse($values, true)])->assertOk();
            $this->assertEquals(150.40251572327045, json_decode($this->payload()['rows_json'], true)[0]['very long']);

            // An integer that JavaScript can't hold is refused, never saved as another number. The rows have none:
            // their integers are counts, days and ids of nothing.
            $this->assertSame(422, $send([['value' => 2 ** 53 + 1]])->getStatusCode());
        } finally {
            ini_set('serialize_precision', $old);
        }
    }

    #[DataProvider('precisions')]
    public function test_S_334_9_10_every_real_answer_can_be_saved_through_node(string $precision): void
    {
        $old = ini_set('serialize_precision', $precision);
        try {
            $this->seedDataset();
            DB::table('page_item_settings')->where('page_name', 'Pahina Beta')->update(['comment' => " \u{1F44D} \"it's\"\r\nline\u{2028} \\ \u{00F1}\u{0303} "]);
            foreach (self::views() as $name => [$role, $query]) {
                foreach (['ceo', 'marketing'] as $viewAs) {
                    $res = $this->open($query + ['view_as' => $viewAs])->assertOk();
                    $this->assertGreaterThan(0, count($res->json('rows')));
                    $this->assertSame(0, $this->largeIntegers($res->json('rows')), "$name: no integer above 2^53");
                    $saved = $this->throughNode($res->getContent(), [
                        'start_date' => $query['start_date'], 'end_date' => $query['end_date'], 'partial_date' => $query['partial_date'] ?? null,
                        'view_as' => $viewAs, 'snapshot' => $res->json('update.snapshot.id'),
                    ]);
                    $this->assertSame(200, $saved->getStatusCode(), "$name, $viewAs: " . $saved->getContent());
                    $this->assertSame($res->json('rows'), json_decode($this->payload()['rows_json'], true), "$name, $viewAs");
                }
            }
        } finally {
            ini_set('serialize_precision', $old);
        }
    }

    /**
     * The size of a large snapshot: the rows are once in the request and twice in what is stored. Outside production,
     * with made-up rows. With OWNER_PRIVATE_334_SIZE=1 it prints the sizes.
     */
    public function test_S_334_9_13_a_large_snapshot_keeps_both_copies_of_its_rows(): void
    {
        $query = $this->ready('ceo-7');
        $row = $this->open($query)->assertOk()->json('rows.0');
        $this->assertGreaterThan(50, count($row), 'a real row');
        $view = ['start' => self::END, 'end' => self::END, 'partial' => null, 'view_as' => 'ceo'];
        $note = fn (int $length) => mb_substr(str_repeat("Ni\u{00F1}a said \"ok\" \u{1F44D} at 10:00\n", intdiv($length, 20) + 1), 0, $length);
        foreach ([[150, 0], [150, 1000], [300, 2000]] as [$pages, $length]) {
            $rows = [];
            for ($i = 0; $i < $pages; $i++) {
                $rows[] = ['page_name' => "Pahina $i", 'page_key' => "pahina $i"] + array_fill_keys(['action_comment', 'claude_action', 'ceo_action', 'rts_comment'], $note($length)) + $row;
            }
            $sent = json_decode(response()->json($rows)->getContent(), true);
            $record = SnapshotRecords::add((int) auth()->id(), $view, [], '2026-11-29 10:00', $rows);
            $body = ['start_date' => self::END, 'end_date' => self::END, 'view_as' => 'ceo', 'snapshot' => $record['id'], 'payload' => ['cols' => [], 'rows' => $sent]];
            $this->save($body)->assertOk();
            $stored = (string) DB::table('owner_private_snapshots')->orderByDesc('id')->value('payload');
            $payload = json_decode($stored, true);
            $this->assertSame($sent, json_decode($payload['rows_json'], true));
            $this->assertCount($pages, $payload['rows']);
            // What a browser sends: JSON.stringify leaves these characters as they are.
            $request = strlen(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->assertGreaterThan(2 * $request, strlen($stored), 'both copies, with the escapes of the second one');
            if (getenv('OWNER_PRIVATE_334_SIZE') === '1') fwrite(STDERR, sprintf("%d pages, 4 notes of %d characters: request %.2f MB, stored %.2f MB\n", $pages, $length, $request / 1e6, strlen($stored) / 1e6));
        }
    }

    private function largeIntegers(array $values): int
    {
        $n = 0;
        array_walk_recursive($values, function ($v) use (&$n) { if (is_int($v) && abs($v) >= 2 ** 53) $n++; });

        return $n;
    }

    public function test_S_334_9_5_after_an_update_calculating_and_refresh_the_new_numbers_can_be_saved(): void
    {
        // A changed day: the old numbers, the update, the final answer.
        $query = $this->ready('ceo-30-today');
        $this->addTodayOrders();
        SummaryDays::ordersChanged([self::TODAY]);
        $since = $this->open($query)->assertOk()->json('update.since');
        $this->warm();
        $res = $this->poll($query, $since)->assertOk();
        $this->assertSame('fresh', $res->json('update.state'));
        $this->save($this->body($res))->assertOk();
        $this->assertEquals(self::normal(['rows' => $this->fullCompute($query)['rows']])['rows'], self::normal(['rows' => $this->payload()['rows']])['rows']);

        // Refresh, also when the id of the numbers before it has ended, and when a first try ended with newer changes.
        $this->later(11);
        $this->assertRefused($this->body($res), self::EXPIRED);
        $since = $this->open($query + ['refresh' => 1])->assertOk()->json('update.since');
        $this->warm();
        $this->addTodayOrders();
        SummaryDays::ordersChanged([self::TODAY]);
        $newer = $this->poll($query, $since)->assertOk();
        $this->save($this->body($this->assertNewer($newer, true, 'all of it was read by that update')))->assertOk();
        $since = $this->open($query + ['refresh' => 1])->assertOk()->json('update.since');
        $this->warm();
        $res = $this->poll($query, $since)->assertOk();
        $this->save($this->body($res))->assertOk();

        // Nothing was saved: "Calculating…", in the background, then the answer.
        Cache::flush();
        config(['owner_private.inline_seconds' => 0]);
        $asked = $this->open($query)->assertStatus(202)->json('update.since');
        $this->warm();
        $res = $this->open($query + ['asked' => $asked])->assertOk();
        $this->save($this->body($res))->assertOk();
        $this->assertSame(4, DB::table('owner_private_snapshots')->count());
    }
}
