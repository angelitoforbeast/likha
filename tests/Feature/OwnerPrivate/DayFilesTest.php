<?php

namespace Tests\Feature\OwnerPrivate;

use App\Services\OwnerPrivate\DayFiles;
use App\Services\OwnerPrivate\SummaryDays;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 334, S-334.3: every saved day is also a file on the private local disk. When the cache has no entry, the file
 * gives the first numbers; it is read again unless its marks are still the current ones. A file that is missing,
 * broken or of another shape is ignored, with one warning at most, and never breaks the page.
 */
class DayFilesTest extends SavedDaysTestCase
{
    private const DIR = 'owner-private-days';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['owner_private.files' => true]);
    }

    /** The rows of one right orders day. */
    private const DAY_ROWS = [
        'o' => [['pahina alpha', '1 x Zorblat Lamp', 3, 1, 599, 599]],
        'p' => [['pahina alpha', 'Pahina Alpha', '1 x Zorblat Lamp', '1xzorblatlamp', 3, 599, 0]],
        'a' => 'x', 'm' => ['1xzorblatlamp' => '1xzorblatlamp'], 'f' => [],
    ];

    private static function file(string $part, string $day): string
    {
        return self::DIR . "/v2-$part-$day.json";
    }

    private function dir(): string
    {
        return Storage::disk('local')->path(self::DIR);
    }

    /** A day file with this content and a right checksum. */
    private function putFile(string $part, string $day, array $head, mixed $rows): void
    {
        $body = is_string($rows) ? $rows : json_encode($rows, JSON_PRESERVE_ZERO_FRACTION);
        $head += ['v' => 'v2', 'part' => $part, 'day' => $day, 't' => null, 'n' => 1_700_000_000_000_000, 'at' => now()->timestamp - 60, 'sum' => md5($body)];
        Storage::disk('local')->put(self::file($part, $day), json_encode($head) . "\n" . $body);
    }

    public function test_S_334_3_1_with_the_cache_emptied_the_first_open_shows_the_files_numbers_and_then_the_new_ones(): void
    {
        $query = $this->ready();
        $this->assertCount(151, Storage::disk('local')->files(self::DIR));
        $this->later(2);
        $this->changeNov28Orders();
        SummaryDays::ordersChanged([self::END]);
        Cache::flush();   // the entries and all the marks, also the one just set

        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }));
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->assertOk()->json()));
        $this->assertSame(['updating', '2026-11-29 10:00'], [$res->json('update.state'), $res->json('update.as_of')]);
        $this->assertSame(0, $res->json('update.ready'), 'without its marks no file is trusted');
        $this->assertSame([self::DEFAULT_LABEL], array_keys(SummaryDays::wanted()));
        $this->poll($query, $res->json('update.since'))->assertStatus(202);

        $this->assertStringContainsString(': 151 read, 0 missing', $this->warm()[0]);
        $new = $this->poll($query, $res->json('update.since'))->assertOk();
        $this->assertEquals(self::fixture('ceo-30-nov28-import'), self::normal($new->json()));
        $this->assertSame(['fresh', '2026-11-29 10:02'], [$new->json('update.state'), $new->json('update.updated_at')]);
    }

    public function test_S_334_3_1_a_file_is_current_only_while_its_own_marks_are(): void
    {
        $query = $this->ready();
        $forgetEntries = function () {
            foreach (SummaryDays::need(self::START, self::END) as $part => $days) {
                foreach ($days as $d) Cache::forget(self::entryKey($part, $d));
            }
        };

        // The cache dropped the entries and kept the marks: the files are as good as the entries were.
        $forgetEntries();
        $res = null;
        $this->assertSame([], $this->heavy(function () use (&$res, $query) { $res = $this->open($query); }));
        $this->assertSame('fresh', $res->assertOk()->json('update.state'));
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->json()));
        $this->assertSame([], SummaryDays::wanted());

        // The same by age, by a mark, and by one lost mark.
        $this->later(16);
        $this->assertSame('updating', $this->open($query)->assertOk()->json('update.state'));
        $this->warm();
        $forgetEntries();
        foreach ([fn () => SummaryDays::adsChanged(['2026-11-20']), fn () => Cache::forget('owner_private:daytok:ads:2026-11-21')] as $i => $change) {
            $change();
            $res = $this->open($query)->assertOk();
            $this->assertSame('updating', $res->json('update.state'));
            $this->assertSame($res->json('update.total') - 1 - $i, $res->json('update.ready'));
        }
    }

    public function test_S_334_3_1_a_file_holds_exactly_the_rows_and_types_of_the_cache(): void
    {
        $this->ready('ceo-30-today');
        // Text that JSON must keep as it is, and a page named by a number.
        DB::table('ads_manager_reports')->insert(['day' => '2026-11-20', 'page_name' => '12345', 'amount_spent_php' => '10']);
        DB::table('ads_manager_reports')->insert(['day' => '2026-11-20', 'page_name' => '', 'amount_spent_php' => '11.5']);
        DB::table('macro_output')->insert(['PAGE' => 'Piña "Café" \\ / 1', 'ITEM_NAME' => "1 x Ñ\t₱ 😀", 'STATUS' => 'Proceed', 'COD' => '0', 'waybill' => 'W-1', 'ts_date' => '2026-11-20']);
        SummaryDays::touch(SummaryDays::PARTS, ['2026-11-20']);
        $need = SummaryDays::need(self::START, self::END, self::TODAY);
        (new SummaryDays())->load($need, 60.0, PHP_INT_MAX);

        $files = new DayFiles();
        $n = 0;
        foreach ($need as $part => $days) {
            foreach ($days as $d) {
                $e = Cache::get(self::entryKey($part, $d));
                $this->assertSame($e, $files->get('v2', $part, $d), "$part $d");
                $n += count($e['rows']);
            }
        }
        $this->assertGreaterThan(500, $n);
        $this->assertArrayHasKey(12345, $files->get('v2', 'ads', '2026-11-20')['rows']);
    }

    /** @return array<string, array{callable(self): void, 1?: int}> what is done to the files; how many warnings may follow */
    public static function badFiles(): array
    {
        $rows = ['pahina alpha' => 1.5];
        $put = fn (array $head, mixed $r = null) => fn (self $t) => $t->putFile('ads', '2026-11-28', $head, $r ?? $rows);

        return [
            'missing'                 => [fn (self $t) => Storage::disk('local')->delete(self::file('ads', '2026-11-28')), 0],
            'the whole folder missing' => [fn (self $t) => File::deleteDirectory($t->dir()), 0],
            'empty'                   => [fn (self $t) => Storage::disk('local')->put(self::file('ads', '2026-11-28'), '')],
            'not JSON'                => [fn (self $t) => Storage::disk('local')->put(self::file('ads', '2026-11-28'), "<?php echo 1;\n[]")],
            'half of it'              => [fn (self $t) => Storage::disk('local')->put(self::file('ads', '2026-11-28'), substr($all = Storage::disk('local')->get(self::file('ads', '2026-11-28')), 0, intdiv(strlen($all), 2)))],
            'without its last byte'   => [fn (self $t) => Storage::disk('local')->put(self::file('ads', '2026-11-28'), substr(Storage::disk('local')->get(self::file('ads', '2026-11-28')), 0, -1))],
            'one digit changed'       => [fn (self $t) => $t->putFile('ads', '2026-11-28', ['sum' => md5('{"pahina alpha":1.5}')], '{"pahina alpha":9.5}')],
            'serialized PHP'          => [$put([], serialize($rows))],
            'another version'         => [$put(['v' => 'v1'])],
            'another part'            => [$put(['part' => 'orders'])],
            'another day'             => [$put(['day' => '2026-11-27'])],
            'no ticket'               => [$put(['n' => null])],
            'a ticket as text'        => [$put(['n' => '5'])],
            'a time in the future'    => [$put(['at' => 4_000_000_000])],
            'no time'                 => [$put(['at' => 0])],
            'rows as text'            => [$put([], '"rows"')],
            'a row that is a list'    => [$put([], ['pahina alpha' => [1]])],
            'orders as a list'        => [fn (self $t) => $t->putFile('orders', '2026-11-28', [], [['pahina alpha', '1 x Zorblat Lamp', 3, 1, 599, 599]])],
            'orders with a short row' => [fn (self $t) => $t->putFile('orders', '2026-11-28', [], ['o' => [['pahina alpha', '1 x Zorblat Lamp', 3]]] + self::DAY_ROWS)],
            'orders without main items' => [fn (self $t) => $t->putFile('orders', '2026-11-28', [], array_diff_key(self::DAY_ROWS, ['p' => 1]))],
            'a main item with a short row' => [fn (self $t) => $t->putFile('orders', '2026-11-28', [], ['p' => [['pahina alpha', 'Pahina Alpha', 'Lamp']]] + self::DAY_ROWS)],
            'a main item that is a list' => [fn (self $t) => $t->putFile('orders', '2026-11-28', [], ['p' => [['pahina alpha', 'Pahina Alpha', ['x'], 'lamp', 3, 599, 0]]] + self::DAY_ROWS)],
            'orders without their aliases' => [fn (self $t) => $t->putFile('orders', '2026-11-28', [], array_diff_key(self::DAY_ROWS, ['a' => 1]))],
            'an order whose name has no group' => [fn (self $t) => $t->putFile('orders', '2026-11-28', [], ['m' => []] + self::DAY_ROWS)],
            'a family without its label' => [fn (self $t) => $t->putFile('orders', '2026-11-28', [], ['f' => ['lamp' => ['lampfamily']]] + self::DAY_ROWS)],
            'earlier main items with a short run' => [fn (self $t) => $t->putFile('before', '2026-11-28', [], ['h' => ['pahina alpha' => ['lamp', [[599, '2026-11-01']]]], 'a' => 'x', 'm' => []])],
            'earlier main items with a wrong date' => [fn (self $t) => $t->putFile('before', '2026-11-28', [], ['h' => ['pahina alpha' => ['lamp', [[599, 'yesterday', '2026-11-01']]]], 'a' => 'x', 'm' => []])],
            'J&T without its mapping fingerprint' => [function (self $t) {
                $lines = explode("\n", Storage::disk('local')->get(self::file('jnt', '2026-11-27')));
                Storage::disk('local')->put(self::file('jnt', '2026-11-27'), json_encode(array_diff_key(json_decode($lines[0], true), ['mp' => 1])) . "\n" . $lines[1]);
            }],
            'J&T rows by name'        => [fn (self $t) => $t->putFile('jnt', '2026-11-27', [], ['a' => [1, 2, 3, 4, 5, 6, 7]])],
            'a projection without its parts'  => [fn (self $t) => $t->putFile('projection', '2026-11-28', [], ['b' => []])],
            'a projection with a short count' => [fn (self $t) => $t->putFile('projection', '2026-11-28', [], ['b' => ['k' => [599 => ['orders' => 1]]], 'x' => [], 'l' => []])],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_S_334_3_2_a_file_that_is_not_exactly_right_is_ignored(callable $break, int $warnings = 1): void
    {
        $query = $this->ready('ceo-1');
        config(['owner_private.inline_seconds' => 0]);
        $break($this);
        Cache::flush();

        $res = null;
        $warned = $this->warnings(function () use (&$res, $query) { $res = $this->open($query); });
        if (str_contains((string) $this->dataName(), 'earlier main items')) {
            $this->assertEquals(self::fixture('ceo-1'), self::normal($res->assertOk()->json()), 'a light read, so nothing waits');
        } else {
            $this->assertSame('calculating', $res->assertStatus(202)->json('status'), 'a day without numbers, never wrong ones');
        }
        $this->assertCount($warnings, $warned, implode("\n", $warned));

        // The day is read and its file is right again.
        $this->warm();
        $this->assertCount(0, $this->warnings(fn () => $this->open($query)->assertOk()));
        Cache::flush();
        $this->assertEquals(self::fixture('ceo-1'), self::normal($this->open($query)->assertOk()->json()));
    }

    public function test_S_334_3_2_many_broken_files_give_one_warning_per_request(): void
    {
        $query = $this->ready('ceo-7');
        config(['owner_private.inline_seconds' => 0]);
        foreach (Storage::disk('local')->files(self::DIR) as $f) Storage::disk('local')->put($f, 'x');
        Cache::flush();

        $this->assertCount(1, $this->warnings(fn () => $this->open($query)->assertStatus(202)));
    }

    public function test_S_334_3_2_a_folder_that_cannot_be_written_does_not_break_the_page(): void
    {
        Storage::disk('local')->put(self::DIR, 'a file where the folder should be');
        $this->seedDataset();
        $query = self::views()['ceo-30'][1];

        $res = null;
        $warned = $this->warnings(function () use (&$res, $query) { $res = $this->summary('CEO', $query); });
        $this->assertEquals(self::fixture('ceo-30'), self::normal($res->assertOk()->json()));
        $this->assertCount(1, $warned, implode("\n", $warned));
        // The cache works without the files.
        $this->assertSame([], $this->heavy(fn () => $this->open($query)->assertOk()));
        $this->assertCount(0, $this->warnings(fn () => $this->open($query)->assertOk()), 'nothing is written, so nothing is said');
        SummaryDays::touch(['ads'], ['2026-11-20', '2026-11-24']);
        $this->open($query);
        $this->assertCount(1, $this->warnings(fn () => $this->warm()));
    }

    public function test_S_334_3_2_on_a_full_disk_no_half_file_is_kept_and_no_older_file_stays(): void
    {
        $query = $this->ready('ceo-1');
        // A full disk writes only a part of the text.
        $this->app->bind(DayFiles::class, fn () => new class extends DayFiles {
            protected function write(string $path, string $text): bool
            {
                return (int) file_put_contents($path, substr($text, 0, 20)) === strlen($text);
            }
        });
        DB::table('ads_manager_reports')->insert(['day' => self::END, 'page_name' => 'Pahina Alpha', 'amount_spent_php' => '5000']);
        SummaryDays::adsChanged([self::END]);
        $this->open($query)->assertOk();
        $this->assertCount(1, $this->warnings(fn () => $this->warm()));

        $this->assertSame('fresh', $this->open($query)->assertOk()->json('update.state'), 'the cache has the new numbers');
        $this->assertSame([], array_values(array_filter(Storage::disk('local')->files(self::DIR), fn ($f) => str_contains($f, '.tmp') || str_contains($f, 'v2-ads-' . self::END))));
        // With the cache lost, the numbers before the newest ones don't come back as if nothing had happened.
        Cache::flush();
        config(['owner_private.inline_seconds' => 0]);
        $this->open($query)->assertStatus(202);
    }

    public function test_S_334_3_2_two_writers_never_share_a_temporary_file(): void
    {
        $paths = [];
        $files = new class($paths) extends DayFiles {
            public function __construct(public array &$paths)
            {
            }

            protected function write(string $path, string $text): bool
            {
                $this->paths[] = $path;
                if (count($this->paths) === 1) {
                    // The second writer does all of its work while the first one is writing.
                    $this->put('v2', 'ads', '2026-11-28', ['v' => 'v2', 't' => 'b', 'n' => 2, 'at' => now()->timestamp, 'rows' => ['second' => 2.0]]);
                }

                return parent::write($path, $text);
            }
        };
        $this->assertTrue($files->put('v2', 'ads', '2026-11-28', ['v' => 'v2', 't' => 'a', 'n' => 1, 'at' => now()->timestamp, 'rows' => ['first' => 1.0]]));

        $this->assertCount(2, array_unique($paths));
        $this->assertSame(['first' => 1.0], $files->get('v2', 'ads', '2026-11-28')['rows'], 'a whole file (the order is the save lock\'s work, S-334.2.1)');
        $this->assertSame([self::file('ads', '2026-11-28')], Storage::disk('local')->files(self::DIR));
    }

    public function test_S_334_3_3_the_files_are_private_and_no_route_gives_them(): void
    {
        $this->ready('ceo-1');
        $names = Storage::disk('local')->files(self::DIR);
        $this->assertNotEmpty($names);
        foreach ($names as $f) {
            $this->assertMatchesRegularExpression('#^owner-private-days/v2-(orders|ads|jnt|projection|before)-\d{4}-\d{2}-\d{2}\.json$#', $f);
            $lines = explode("\n", Storage::disk('local')->get($f));
            $this->assertCount(2, $lines, $f);
            $this->assertSame(array_merge(['v', 'part', 'day', 't', 'n', 'at', 'sum'], str_contains($f, '-jnt-') ? ['mp'] : []), array_keys(json_decode($lines[0], true)), $f);
            $this->assertIsArray(json_decode($lines[1], true), $f);
        }

        // The real disk is the private one, outside public and its link.
        $disks = require base_path('config/filesystems.php');
        $this->assertSame(storage_path('app/private'), $disks['disks']['local']['root']);
        $this->assertStringNotContainsString('unserialize', file_get_contents(base_path('app/Services/OwnerPrivate/DayFiles.php')));
        // Laravel's own route for the local disk needs a signed address. Nothing makes one for these files.
        $this->assertContains($this->get('/storage/' . $names[0])->getStatusCode(), [403, 404]);
        $this->get('/' . $names[0])->assertNotFound();
        foreach (['app', 'routes', 'resources'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                if ($file->getFilename() === 'DayFiles.php') continue;
                $this->assertStringNotContainsString(self::DIR, $file->getContents(), $file->getPathname());
            }
        }
    }

    public function test_S_334_3_3_files_that_no_range_can_use_are_removed(): void
    {
        config(['owner_private.file_days' => 100]);
        $query = $this->ready('ceo-1');
        $disk = Storage::disk('local');
        $edge = date('Y-m-d', strtotime(self::TODAY . ' -100 days'));
        $old = date('Y-m-d', strtotime(self::TODAY . ' -101 days'));
        $this->putFile('ads', $edge, [], []);
        foreach (['v1-ads-' . self::END . '.json', "v2-ads-$old.json", 'v2-other-' . self::END . '.json', 'v2-ads-2026-11-28.json.tmp-old', 'v2-ads-2026-11-28.json.tmp-new'] as $f) {
            $disk->put(self::DIR . '/' . $f, 'x');
        }
        touch($disk->path(self::DIR . '/v2-ads-2026-11-28.json.tmp-old'), time() - 7200);
        $keep = array_merge([self::file('ads', $edge), self::DIR . '/v2-ads-2026-11-28.json.tmp-new'], array_filter($disk->files(self::DIR), fn ($f) => preg_match('#/v2-(orders|ads|jnt|projection|before)-2026-(09|10|11)-\d\d\.json$#', $f)));
        sort($keep);

        SummaryDays::adsChanged([self::END]);
        $this->open($query);
        $this->warm();

        $left = $disk->files(self::DIR);
        sort($left);
        $this->assertSame($keep, $left);

        // Why they are of no use: load() neither reads nor writes a file outside these days.
        $this->putFile('ads', $old, [], ['pahina alpha' => 1.0]);
        $days = new SummaryDays();
        $this->assertSame([$old], $days->load(['ads' => [$old]], 0.0)['missing']['ads']);
        $disk->delete(self::file('ads', $old));
        $days->load(['ads' => [$old]], 60.0);
        $this->assertFalse($disk->exists(self::file('ads', $old)));
        $this->assertSame([], $days->load(['ads' => [$old]], 0.0)['missing'], 'the cache keeps it, as before');
    }
}
