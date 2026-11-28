<?php

namespace Tests\Feature\PageSettings;

use App\Models\PageSetting;
use App\Services\Chatbot\PageRestriction;
use App\Services\PageSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Tests\Feature\Botcake\BotcakeApiTestCase;

/**
 * Spec 320: two workers that record the same #2022 at the same time deadlock on the page_settings lock (MySQL 1213, SQLSTATE
 * 40001), and the loser's mark was lost. The restriction write is retried, the mark is re-read on each try, and a mark that
 * would not change is not written. The deadlock is forced by a PageSettings whose set() fails like MySQL does.
 */
class PageRestrictionDeadlockTest extends BotcakeApiTestCase
{
    private const DATED = 'Botcake said "(#2022) You\'re temporarily restricted from messaging users until December 1 at 3:10 AM." (HTTP 200)';
    private const PROBE = 'Forbeast could not send: "sendMessage failed (code 2022, subcode 1404078)" (#2022) subcode 1404078';

    /** A PageSettings whose set() runs $before on the calls listed (1-based), the way a second worker or MySQL would. */
    private function settings(array $before = []): PageSettings
    {
        $s = new class($before) extends PageSettings {
            public int $calls = 0;
            /** @var array<int, string> the keys written */
            public array $wrote = [];

            public function __construct(private array $before)
            {
            }

            public function set(string $page, string $provider, string $key, string $value, bool $secret = false, ?int $userId = null, bool $system = false, ?string $source = null): array
            {
                $this->calls++;
                $this->wrote[] = $key;
                if (isset($this->before[$this->calls])) ($this->before[$this->calls])($this);

                return parent::set($page, $provider, $key, $value, $secret, $userId, $system, $source);
            }

            public function real(): PageSettings
            {
                return new PageSettings();
            }
        };
        $this->app->instance(PageSettings::class, $s);

        return $s;
    }

    private static function deadlock(): QueryException
    {
        return new QueryException('mysql', 'select * from `page_settings` where lower(trim(`page_name`)) = ? and `provider` = ? and `key` = ? and `active` = ? order by `id` desc for update',
            ['page uno', 'chatbot', 'restricted_until', 1], new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001));
    }

    private function mark(): array
    {
        $s = new PageSettings();

        return [$s->get('Page Uno', 'chatbot', PageRestriction::UNTIL_KEY), $s->get('Page Uno', 'chatbot', PageRestriction::BY_KEY)];
    }

    private function active(string $key): int
    {
        return PageSetting::where('provider', 'chatbot')->where('key', $key)->where('active', true)->count();
    }

    protected function setUp(): void
    {
        parent::setUp();
        (new PageSettings())->set('Page Uno', 'botcake', 'page_id', '1001');
        $this->travelTo('2026-10-20 10:00:00');
        Exceptions::fake();
    }

    public function test_s_320_4_1_a_deadlock_on_the_first_attempt_still_stores_the_mark_and_reports_nothing(): void
    {
        $s = $this->settings([1 => fn () => throw self::deadlock()]);

        app(PageRestriction::class)->note(1001, 'failed', self::DATED);

        $this->assertSame(['2026-12-01 03:10:00', 'date'], $this->mark());
        Exceptions::assertNothingReported();
        $this->assertSame([PageRestriction::UNTIL_KEY, PageRestriction::UNTIL_KEY, PageRestriction::BY_KEY], $s->wrote);
    }

    public function test_s_320_4_1_a_deadlock_on_a_probe_mark_still_stores_it(): void
    {
        $this->settings([1 => fn () => throw self::deadlock()]);

        app(PageRestriction::class)->note(1001, 'failed', self::PROBE);

        $this->assertSame(['2026-10-20 10:30:00', 'probe'], $this->mark());
        Exceptions::assertNothingReported();
    }

    public function test_s_320_4_2_the_worker_that_lost_the_race_rereads_the_mark_the_winner_stored_and_writes_nothing(): void
    {
        // The other worker commits the same mark, then this worker's lock wait ends in a deadlock.
        $s = $this->settings([1 => function (PageSettings $me) {
            $other = $me->real();
            $other->set('Page Uno', 'chatbot', PageRestriction::UNTIL_KEY, '2026-12-01 03:10:00', system: true);
            $other->set('Page Uno', 'chatbot', PageRestriction::BY_KEY, 'date', system: true);
            throw self::deadlock();
        }]);

        app(PageRestriction::class)->note(1001, 'failed', self::DATED);

        $this->assertSame(['2026-12-01 03:10:00', 'date'], $this->mark());
        $this->assertSame(1, $s->calls, 'the retry found the mark already stored and wrote nothing');
        $this->assertSame([1, 1], [$this->active(PageRestriction::UNTIL_KEY), $this->active(PageRestriction::BY_KEY)]);
        Exceptions::assertNothingReported();
    }

    public function test_s_320_4_3_a_mark_that_would_not_change_is_not_written(): void
    {
        app(PageRestriction::class)->note(1001, 'failed', self::DATED);
        $s = $this->settings();

        app(PageRestriction::class)->note(1001, 'failed', self::DATED); // the same date
        app(PageRestriction::class)->note(1001, 'failed', self::PROBE); // held already: a guess does not replace the date
        $this->assertSame(0, $s->calls);

        // A new date: only the date is written; restricted_by stays "date".
        app(PageRestriction::class)->note(1001, 'failed', str_replace('December 1 at 3:10 AM', 'December 2 at 4:00 PM', self::DATED));
        $this->assertSame([PageRestriction::UNTIL_KEY], $s->wrote);
        $this->assertSame(['2026-12-02 16:00:00', 'date'], $this->mark());
        Exceptions::assertNothingReported();
    }

    public function test_s_320_4_4_a_deadlock_on_every_attempt_gives_up_after_a_few_tries_and_is_reported_once(): void
    {
        $s = $this->settings(array_fill(1, 10, fn () => throw self::deadlock()));

        app(PageRestriction::class)->note(1001, 'failed', self::DATED);

        $this->assertSame(3, $s->calls);
        $this->assertSame([null, null], $this->mark());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(QueryException::class);
    }

    public function test_s_320_4_4_another_error_is_not_retried(): void
    {
        $s = $this->settings([1 => fn () => throw new \RuntimeException('disk full')]);

        app(PageRestriction::class)->note(1001, 'failed', self::DATED);

        $this->assertSame(1, $s->calls);
        Exceptions::assertReported(\RuntimeException::class);
    }
}
