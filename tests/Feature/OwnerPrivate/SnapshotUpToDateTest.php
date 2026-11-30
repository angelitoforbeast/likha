<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SnapshotRecords;
use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Spec 334, S-334.9, the server: a snapshot is kept for good. It can be saved for 10 minutes from a complete, fresh
 * answer, also when newer orders come meanwhile, and only with the rows, range and filters of that answer. The server
 * knows them from its own record; what the browser says about how new its rows are doesn't count.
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

    private const EXPIRED = 'These numbers can no longer be saved (only for 10 minutes after they were loaded as "Updated"). Press Refresh, and save when the line says "Updated".';
    private const OTHER = 'This is not what was loaded. Press Refresh, and save when the line says "Updated".';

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
        $this->assertSame(['newer', null], [$newer->json('update.state'), $newer->json('update.snapshot')]);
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
        $this->assertSame(3, DB::table('owner_private_snapshots')->count());
    }
}
