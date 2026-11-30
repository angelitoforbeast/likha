<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 334, S-334.5.6, the server: a snapshot is kept for good, so it is refused when its page says that its numbers
 * aren't up to date, when it doesn't say, and when the saved days of its range have changed or are no longer current.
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

    /** Saves what the page would send for this answer. */
    private function save(array $query, mixed $update): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/owner/private/snapshots', array_filter([
            'start_date' => $query['start_date'], 'end_date' => $query['end_date'], 'partial_date' => $query['partial_date'] ?? null,
            'view_as' => 'ceo', 'rows_count' => 1, 'skipped_count' => 0, 'payload' => ['rows' => [['page_name' => 'Pahina Alpha']], 'update' => ['state' => 'fresh']],
            'update' => $update,
        ], fn ($v) => $v !== null));
    }

    private function saved(): int
    {
        return DB::table('owner_private_snapshots')->count();
    }

    public function test_S_334_5_6_fresh_numbers_are_saved_with_only_light_reads(): void
    {
        $query = $this->ready();
        $update = $this->open($query)->assertOk()->json('update');
        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query, $update) { $res = $this->save($query, ['state' => $update['state'], 'since' => $update['since']]); }));
        $res->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(1, $this->saved());
        $this->assertSame('fresh', json_decode(DB::table('owner_private_snapshots')->value('payload'), true)['update']['state']);
        $this->assertSame([], SummaryDays::wanted(), 'a save asks for no reads');
    }

    /** @return array<string, array{mixed}> */
    public static function declarations(): array
    {
        return [
            'updating' => [['state' => 'updating', 'since' => '9999999999999999']],
            'newer'    => [['state' => 'newer', 'since' => '9999999999999999']],
            'failed'   => [['state' => 'failed', 'since' => '9999999999999999']],
            'no state' => [['since' => '9999999999999999']],
            'a list as state' => [['state' => ['fresh'], 'since' => '9999999999999999']],
            'no since' => [['state' => 'fresh']],
            'a wrong since' => [['state' => 'fresh', 'since' => 'all']],
            'a tab from before this release' => [null],
        ];
    }

    #[DataProvider('declarations')]
    public function test_S_334_5_6_a_snapshot_that_does_not_say_fresh_is_refused(mixed $update): void
    {
        $query = $this->ready('ceo-1');
        $this->open($query)->assertOk();
        $res = $this->save($query, $update)->assertStatus(422);
        $this->assertStringContainsString('Snapshot not saved', $res->json('message'));
        $this->assertSame(0, $this->saved());
    }

    public function test_S_334_5_6_it_is_refused_when_the_days_are_no_longer_the_current_ones(): void
    {
        $query = $this->ready('ceo-7');
        $fresh = function () use ($query): array {
            $u = $this->open($query)->assertOk()->json('update');
            $this->assertSame('fresh', $u['state']);

            return ['state' => 'fresh', 'since' => $u['since']];
        };
        $update = $fresh();

        // Changed after the page loaded; changed and already read again; too old; one day lost; another range.
        SummaryDays::adsChanged(['2026-11-25']);
        $this->save($query, $update)->assertStatus(422);
        (new SummaryDays())->load(['ads' => ['2026-11-25']], 60.0, PHP_INT_MAX);
        $this->save($query, $update)->assertStatus(422);
        $update = $fresh();
        $this->save($query, $update)->assertOk();
        $this->later(16);
        $this->save($query, $update)->assertStatus(422);
        $this->assertSame([], SummaryDays::wanted());
        $this->open($query);
        $this->warm();
        $update = $fresh();
        Cache::forget(self::entryKey('ads', '2026-11-25'));
        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query, $update) { $res = $this->save($query, $update); }));
        $res->assertStatus(422);
        $this->save(['start_date' => '2026-10-01', 'end_date' => '2026-10-02'], $update)->assertStatus(422);
        $this->assertSame(1, $this->saved());
    }

    public function test_S_334_5_6_only_the_ceo_saves_as_before(): void
    {
        $query = $this->ready('ceo-1');
        $update = $this->open($query, 'Marketing')->assertOk()->json('update');
        $this->save($query, ['state' => 'fresh', 'since' => $update['since']])->assertNotFound();
        $this->assertSame(0, $this->saved());
    }
}
