<?php

namespace Tests\Feature\Company\S382;

use App\Services\PancakeIdAutoMapper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/PancakeAutoMapTestCase.php';

/**
 * Spec 382 S-382.A: unmapped Pancake page ids get their pancake_id row from the ads catalog, only when the catalog has
 * exactly one name for the id and that name is not mapped to another id; existing mappings are never changed.
 */
class AutoMapTest extends PancakeAutoMapTestCase
{
    /** An upload of one conversation per page id (a phone number in the chat, so each row is saved). */
    private function upload(array $pageIds): void
    {
        $rows = [];
        foreach ($pageIds as $i => $id) $rows[] = ['Order po 0917 123 456' . $i, 'Buyer ' . $i, null, (string) $id];
        $log = $this->import($this->xlsx($rows, false));
        $this->assertSame('done', $log->status);
    }

    public function test_S_382_A_1_an_unmapped_id_with_one_catalog_name_is_mapped_after_an_upload(): void
    {
        $this->ad('7001', ' isavelle essentials ');   // same name, other case and spaces: still one name
        $this->ad('7001', 'Isavelle Essentials');
        $this->ad('7001', '');                         // empty names don't count
        $this->ad('7001', null);
        $this->ad('7009', 'Not In This File');         // in the catalog, unmapped, but not in the file
        $this->conversation('7009');

        $this->upload(['7001']);

        $this->assertSame(['7001' => 'Isavelle Essentials'], $this->mappings(), 'only the file\'s ids; the newest spelling');
        $this->assertSame(1, DB::table('pancake_conversations')->where('pancake_page_id', '7001')->count());
    }

    public function test_S_382_A_1_the_newest_catalog_spelling_is_kept_trimmed(): void
    {
        $this->ad('7002', '  Shop  Two ', 10);
        $this->ad('7002', 'SHOP  TWO', 5);

        $this->upload(['7002']);

        $this->assertSame(['7002' => 'Shop  Two'], $this->mappings());
    }

    public function test_S_382_A_2_an_id_with_two_catalog_names_stays_unmapped(): void
    {
        $this->ad('7003', 'Old Name');
        $this->ad('7003', 'New Name');

        $this->upload(['7003']);

        $this->assertSame([], $this->mappings());
        $run = app(PancakeIdAutoMapper::class)->map(['7003'], true);
        $this->assertSame(1, $run['counts'][PancakeIdAutoMapper::SEVERAL_NAMES]);
    }

    public function test_S_382_A_3_a_name_mapped_to_another_id_stays_unmapped_and_the_row_is_untouched(): void
    {
        $this->mapPage('Shop Taken', '6000');
        $before = (array) DB::table('pancake_id')->first();
        $this->ad('7004', 'shop taken ');

        $this->upload(['7004']);

        $this->assertSame(['6000' => 'Shop Taken'], $this->mappings());
        $this->assertSame($before, (array) DB::table('pancake_id')->first());
        $run = app(PancakeIdAutoMapper::class)->map(['7004'], true);
        $this->assertSame(1, $run['counts'][PancakeIdAutoMapper::NAME_TAKEN]);
    }

    public function test_S_382_A_4_an_id_not_in_the_catalog_stays_unmapped(): void
    {
        $this->ad('7999', 'Some Other Page');

        $this->upload(['7005']);

        $this->assertSame([], $this->mappings());
        $run = app(PancakeIdAutoMapper::class)->map(['7005'], true);
        $this->assertSame(1, $run['counts'][PancakeIdAutoMapper::NOT_IN_CATALOG]);
    }

    public function test_S_382_A_5_the_dry_run_writes_nothing_and_prints_counts(): void
    {
        $this->seedEveryCase();
        $before = $this->mappings();

        $code = Artisan::call('pancake:auto-map', ['--dry-run' => true]);
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertSame($before, $this->mappings());
        foreach ([
            'Dry run, nothing written. Unmapped Pancake page ids: 6',
            'would be mapped: 1',
            'not in catalog: 1',
            'several names: 1',
            'name already mapped to another id: 1',
            'name shared by several unmapped ids: 2',
            '8001', 'Fresh Page',
        ] as $line) $this->assertStringContainsString($line, $out);
        // The would-be rows show the page id and name only.
        $this->assertStringNotContainsString('created_at', $out);
    }

    public function test_S_382_A_6_running_the_command_twice_is_idempotent(): void
    {
        $this->seedEveryCase();

        $this->assertSame(0, Artisan::call('pancake:auto-map'));
        $this->assertStringContainsString('mapped: 1', Artisan::output());
        $after = DB::table('pancake_id')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertSame(['6000' => 'Shop Taken', '8001' => 'Fresh Page'], $this->mappings());

        $this->assertSame(0, Artisan::call('pancake:auto-map'));
        $out = Artisan::output();
        $this->assertStringContainsString('Unmapped Pancake page ids: 5', $out);
        $this->assertStringContainsString('mapped: 0', $out);
        $this->assertSame($after, DB::table('pancake_id')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
    }

    public function test_S_382_A_7_existing_mappings_are_never_changed(): void
    {
        // A hand-made mapping whose name differs from the catalog, and one whose id has two catalog names.
        $this->mapPage('Hand Name', '9001');
        $this->mapPage('Another Hand Name', '9002');
        $this->ad('9001', 'Catalog Name');
        $this->ad('9002', 'X');
        $this->ad('9002', 'Y');
        $this->conversation('9001');
        $this->conversation('9002');
        $before = DB::table('pancake_id')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->upload(['9001', '9002']);
        Artisan::call('pancake:auto-map');
        $run = app(PancakeIdAutoMapper::class)->map(['9001', '9002']);

        $this->assertSame([], $run['candidates']);
        $this->assertSame($before, DB::table('pancake_id')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
    }

    public function test_S_382_A_the_reads_are_bounded(): void
    {
        $this->seedEveryCase();
        DB::enableQueryLog();
        Artisan::call('pancake:auto-map');
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        foreach ($sql as $q) {
            $this->assertStringNotContainsStringIgnoringCase('create table', $q);
            if (preg_match('/from "(ad_catalog|pancake_id|pancake_conversations)"/', $q, $m) && str_starts_with($q, 'select')) {
                $this->assertMatchesRegularExpression('/ limit \d+/', $q, "unbounded read of {$m[1]}: {$q}");
            }
        }
    }

    public function test_S_382_A_moved_catalog_rows_with_ids_from_1e9_are_read(): void
    {
        $this->ad('8100', 'Moved Page', 1_000_000_005);
        $this->ad('8101', 'Low Page', 3);
        $this->conversation('8100');
        $this->conversation('8101');

        Artisan::call('pancake:auto-map');

        $this->assertSame(['8100' => 'Moved Page', '8101' => 'Low Page'], $this->mappings());
    }

    public function test_S_382_A_a_failing_auto_map_never_fails_the_upload(): void
    {
        $this->ad('7010', 'Page Ten');
        $this->app->instance(PancakeIdAutoMapper::class, new class extends PancakeIdAutoMapper {
            public function map(iterable $pageIds, bool $dryRun = false): array { throw new \RuntimeException('boom'); }
        });

        $this->upload(['7010']);

        $this->assertSame(1, DB::table('pancake_conversations')->where('pancake_page_id', '7010')->count());
        $this->assertSame([], $this->mappings());
    }

    /**
     * Unmapped ids of every kind, each with a conversation: 8001 one name (mapped), 8002 two names, 8003 a name mapped to
     * 6000, 8004 not in the catalog, 8005 and 8006 the same single name; 6000 already mapped.
     */
    private function seedEveryCase(): void
    {
        $this->mapPage('Shop Taken', '6000');
        $this->ad('6000', 'Shop Taken');
        $this->ad('8001', 'Fresh Page');
        $this->ad('8002', 'Name A');
        $this->ad('8002', 'Name B');
        $this->ad('8003', 'SHOP TAKEN');
        $this->ad('8005', 'Twin Page');
        $this->ad('8006', 'twin page');
        foreach (['6000', '8001', '8002', '8003', '8004', '8005', '8006'] as $id) $this->conversation($id);
    }
}
