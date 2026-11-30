<?php

namespace Tests\Feature\PageSettings;

use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use ReflectionProperty;
use RuntimeException;
use Tests\Feature\Botcake\BotcakeApiTestCase;

/**
 * Spec 337 S-337.4: ang iisang kopya ng settings habang tumatakbo ang listahan. Ang MEMO_TTL ay sa totoong orasan
 * (microtime), kaya ang "lampas 2 s" ay ginagaya: ang oras ng bawat laman ng memo ay ibinabalik sa nakaraan.
 */
class PageSettingsSnapshotTest extends BotcakeApiTestCase
{
    private const A = 'Page A';
    private const B = 'Page B';

    private int $reads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::A, self::B] as $p) $this->settings()->set($p, 'chatbot', 'price', '100');
        Event::listen([RetrievingKey::class, RetrievingManyKeys::class], function () { $this->reads++; });
    }

    private function settings(): PageSettings
    {
        return app(PageSettings::class);
    }

    private function nextRequest(): void
    {
        app()->forgetScopedInstances();
    }

    /** Lampas na sa MEMO_TTL ang lahat ng nasa memo ng kasalukuyang request. */
    private function later(): void
    {
        $p = new ReflectionProperty(PageSettings::class, 'memo');
        $p->setValue($this->settings(), array_map(fn ($e) => [$e[0] - 60, $e[1]], $p->getValue($this->settings())));
    }

    /** @return array{0: int, 1: int, 2: mixed} ilang basa ng cache, ilang query, at ang sagot */
    private function cost(callable $work): array
    {
        [$this->reads, $queries] = [0, 0];
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $out = $work();
            $queries = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        return [$this->reads, $queries, $out];
    }

    private function price(string $page): ?string
    {
        return $this->settings()->get($page, 'chatbot', 'price');
    }

    /** Ang sulat ng ibang proseso: hindi nakikita ng request na ito ang memo o ang kopya nito. */
    private function elsewhere(string $page, string $value): void
    {
        $mine = $this->settings();
        $this->nextRequest();
        $this->settings()->set($page, 'chatbot', 'price', $value);
        app()->instance(PageSettings::class, $mine);
    }

    public function test_S_337_4_1_after_preload_no_read_is_made_again_however_long_the_request_takes(): void
    {
        $this->nextRequest();
        $got = $this->settings()->snapshot(function () {
            $this->settings()->preload([self::A, self::B]);

            return $this->cost(function () {
                $out = [];
                foreach ([1, 2] as $round) {
                    $this->later();
                    foreach ([self::A, self::B] as $p) $out[] = [$this->price($p), $this->settings()->all($p, 'chatbot'), $this->settings()->allWithIds($p, 'chatbot')[
                        'price']['value']];
                }

                return $out;
            });
        });
        $this->assertSame([0, 0], array_slice($got, 0, 2));
        $this->assertSame(array_fill(0, 4, ['100', ['price' => '100'], '100']), $got[2]);
    }

    public function test_S_337_4_1_a_page_that_changes_elsewhere_keeps_its_first_value_until_the_end(): void
    {
        $this->nextRequest();
        $this->settings()->snapshot(function () {
            $this->settings()->preload([self::A]);
            $this->elsewhere(self::A, '200');
            $this->later();
            $this->assertSame('100', $this->price(self::A));
            $this->settings()->preload([self::A]);
            $this->assertSame('100', $this->price(self::A), 'a second preload keeps the first copy');
        });
        $this->later();
        $this->assertSame('200', $this->price(self::A), 'after the snapshot: the present rule');
    }

    public function test_S_337_4_2_the_values_are_the_same_with_none_some_or_all_pages_in_the_cache(): void
    {
        $read = fn () => array_map(fn ($p) => $this->settings()->allWithIds($p, 'chatbot'), [self::A, self::B, 'No such page']);
        foreach ([[], [self::A], [self::A, self::B]] as $cached) {
            Cache::flush();
            foreach ($cached as $p) {
                $this->nextRequest();
                $this->price($p);
            }
            $this->nextRequest();
            $plain = $read();
            Cache::flush();
            foreach ($cached as $p) {
                $this->nextRequest();
                $this->price($p);
            }
            $this->nextRequest();
            $this->assertSame($plain, $this->settings()->snapshot(function () use ($read) {
                $this->settings()->preload([self::A, self::B, 'No such page']);

                return $read();
            }));
        }
    }

    public function test_S_337_4_3_a_held_fill_lock_is_never_waited_for_after_preload_and_only_once_for_a_page_it_did_not_find(): void
    {
        Sleep::fake();
        Cache::flush();
        $this->nextRequest();
        foreach ([self::A, 'No such page'] as $p) Cache::lock('page-settings:fill:' . sha1((new PageSettings)->pageKey($p)), 60)->get();
        $this->settings()->snapshot(function () {
            $this->settings()->preload([self::A, 'No such page']);
            $this->later();
            $this->assertSame('100', $this->price(self::A));
            Sleep::assertNeverSlept();

            $this->assertNull($this->price('No such page'));
            Sleep::assertSleptTimes(40); // ang kasalukuyang hintay: 2 s, 50 ms bawat subok
            foreach ([1, 2, 3] as $i) {
                $this->later();
                $this->assertNull($this->price('No such page'));
            }
            Sleep::assertSleptTimes(40);
        });
    }

    public function test_S_337_4_4_the_snapshot_ends_after_a_result_an_exception_and_nested_use_and_never_reaches_another_request(): void
    {
        $this->nextRequest();
        $s = $this->settings();
        $change = function (string $to) {
            $this->elsewhere(self::A, $to);
            $this->later();
        };

        $s->snapshot(fn () => $s->preload([self::A]));
        $change('101');
        $this->assertSame('101', $this->price(self::A), 'after a result');

        try {
            $s->snapshot(function () use ($s) {
                $s->preload([self::A]);
                throw new RuntimeException('stop');
            });
            $this->fail('the exception must reach the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('stop', $e->getMessage());
        }
        $change('102');
        $this->assertSame('102', $this->price(self::A), 'after an exception');

        $s->snapshot(function () use ($s, $change) {
            $s->preload([self::A]);
            $this->assertSame('inner', $s->snapshot(fn () => 'inner'));
            $change('103');
            $this->assertSame('102', $this->price(self::A), 'the inner one does not end the outer one');

            // Ibang request, at ang sariling basa ng chatbot (sariling PageSettings): walang kopya.
            $this->nextRequest();
            $this->assertSame('103', $this->price(self::A));
            $this->assertSame('103', (new PageSettings)->get(self::A, 'chatbot', 'price'));
            app()->instance(PageSettings::class, $s);
        });
        $change('104');
        $this->assertSame('104', $this->price(self::A));
        $this->assertSame('104', $s->snapshot(fn () => $this->price(self::A)), 'used again');
    }

    public function test_S_337_4_5_a_write_or_forget_during_a_snapshot_clears_the_page_outside_and_inside_a_transaction(): void
    {
        $this->nextRequest();
        $s = $this->settings();
        $s->snapshot(function () use ($s) {
            $s->preload([self::A, self::B]);
            $s->set(self::A, 'chatbot', 'price', '200');
            $this->assertSame(['200', '100'], [$this->price(self::A), $this->price(self::B)]);

            $this->elsewhere(self::B, '300');
            PageSettings::forget(self::B);
            $this->assertSame('300', $this->price(self::B), 'forget() alone');

            DB::beginTransaction();
            $s->set(self::A, 'chatbot', 'price', '400');
            $this->assertSame('400', $this->price(self::A));
            DB::commit();
            $this->later();
            $this->assertSame('400', $this->price(self::A));

            DB::beginTransaction();
            $s->set(self::A, 'chatbot', 'price', '500');
            $this->assertSame('500', $this->price(self::A));
            DB::rollBack();
            $this->later();
            $this->assertSame('400', $this->price(self::A), 'a value that was rolled back never stays in the snapshot');
            $this->later();
            $this->assertSame('400', $this->price(self::A));
        });
        $cached = Cache::get(PageSettings::cacheKey(self::A));
        $this->assertTrue($cached === null || $cached['m']['chatbot.price'][0] === '400', 'no old or rolled back map in the shared cache');
        $this->nextRequest();
        $this->assertSame('400', $this->price(self::A));
    }

    public function test_S_337_4_5_preload_inside_a_later_transaction_keeps_nothing_that_is_rolled_back(): void
    {
        $this->nextRequest();
        $this->settings()->snapshot(function () {
            DB::beginTransaction();
            $this->settings()->set(self::A, 'chatbot', 'price', '900');
            Cache::flush();
            $this->settings()->preload([self::A]);
            $this->assertSame('900', $this->price(self::A));
            DB::rollBack();
            $this->later();
            $this->assertSame('100', $this->price(self::A));
        });
    }

    public function test_S_337_C18_once_keeps_nothing_from_a_transaction_that_is_rolled_back(): void
    {
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_04_10_000003_create_app_settings_table.php']);
        $this->nextRequest();
        $s = $this->settings();
        $keys = fn () => array_column((new ChatbotFields)->columns(), 'key');
        $s->snapshot(function () use ($s, $keys) {
            $this->assertNotContains('rolled_back', $keys());
            DB::beginTransaction();
            $s->set(self::A, 'chatbot', 'rolled_back', 'x');
            $this->assertContains('rolled_back', $keys(), 'inside the transaction: its own write');
            $n = 0;
            $count = function () use (&$n) { return ++$n; };
            $this->assertSame([1, 2], [$s->once('test', $count), $s->once('test', $count)], 'inside it, nothing is kept');
            DB::rollBack();
            $this->assertNotContains('rolled_back', $keys(), 'after the rollback: the key is gone');
            $this->assertSame([3, 3], [$s->once('test', $count), $s->once('test', $count)], 'and kept again');
        });
    }

    public function test_S_337_dup_the_keys_in_use_are_read_once_in_a_snapshot_again_after_a_write_and_every_time_outside(): void
    {
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_04_10_000003_create_app_settings_table.php']);
        $this->nextRequest();
        $distinct = function (callable $work): int {
            $n = 0;
            DB::listen(function ($e) use (&$n) { if (str_contains($e->sql, 'select distinct') && str_contains($e->sql, 'page_settings')) $n++; });
            $work();
            app('events')->forget(\Illuminate\Database\Events\QueryExecuted::class);

            return $n;
        };
        $keys = fn () => array_column((new ChatbotFields)->columns(), 'key');

        $this->assertSame(2, $distinct(fn () => [$keys(), $keys()]), 'outside: as today');
        $this->assertSame(1, $distinct(fn () => $this->settings()->snapshot(fn () => [$keys(), $keys()])));
        $this->settings()->snapshot(function () use ($keys) {
            $this->assertNotContains('brand_new', $keys());
            $this->settings()->set(self::A, 'chatbot', 'brand_new', 'x');
            $this->assertContains('brand_new', $keys(), 'a value saved in the same request');
            $this->assertSame('added_one', (new ChatbotFields)->add('Added one')['key']);
            $this->assertContains('added_one', $keys(), 'a column added in the same request');
        });
        $this->assertContains('brand_new', $keys());
    }
}
