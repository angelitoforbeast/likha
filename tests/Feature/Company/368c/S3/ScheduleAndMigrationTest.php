<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once __DIR__ . '/SliceS3TestCase.php';

use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368c slice 3: the per-company order-encode commands run once per active company from a forEachActive loop (D7,
 * open item 13) and never for an inactive company (D6); the migrations are rerun-safe and widen with one statement.
 */
class ScheduleAndMigrationTest extends SliceS3TestCase
{
    private const T = 'Shop T';

    /** The commands slice 1 wires into its loop, as the loop calls them: no option for the server's company. */
    private function runLoop(string $command, array $args = []): array
    {
        $ran = [];
        Company::forEachActive(function (string $co) use ($command, $args, &$ran) {
            $ran[] = $co;
            Artisan::call($command, $args + ($co === Company::default() ? [] : ['--company' => $co]));
        });

        return $ran;
    }

    /** A third company listed on the server but not active, with a page of its own (data moved in, not switched on). */
    private function inactiveThird(): void
    {
        DB::table('app_settings')->updateOrInsert(['key' => 'company.third.name'], ['value' => 'Third']);
        // Written raw: slice 1's tag guard refuses an inactive company's tag on save (data moved in before activation).
        PageSetting::withoutEvents(fn () => PageSetting::create(['page_name' => self::T, 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'third', 'active' => true]));
        Company::flush();
    }

    private function encode(string $page): int
    {
        return (int) DB::table('order_encodes')->insertGetId([
            'page' => $page, 'psid' => 1, 'spreadsheet_id' => 'S', 'tab' => 'T', 'row_number' => random_int(1, 1000000), 'input' => '{}', 'outputs' => '{}',
            'mode' => 'import', 'status' => 'done', 'macro_output_id' => $this->order($page, ['APP SCRIPT CHECKER' => 'OK']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_S_368c_13_compare_final_runs_once_per_active_company_and_never_for_an_inactive_one(): void
    {
        $this->twoCompanies();
        $this->inactiveThird();
        $ids = [self::L => $this->encode(self::L), self::I => $this->encode(self::I), self::T => $this->encode(self::T)];

        $this->assertSame(['likha', 'incepxion'], $this->runLoop('order-encode:compare-final'));

        $done = fn (int $id) => DB::table('order_encodes')->where('id', $id)->value('final_compare') !== null;
        $this->assertTrue($done($ids[self::L]));
        $this->assertTrue($done($ids[self::I]));
        $this->assertFalse($done($ids[self::T]));
    }

    public function test_S_368c_13_notes_build_runs_once_per_active_company(): void
    {
        $this->twoCompanies();
        $this->inactiveThird();
        $this->staffFixed(self::L);
        $this->staffFixed(self::I);
        $this->staffFixed(self::T);

        $this->assertSame(['likha', 'incepxion'], $this->runLoop('order-encode:notes-build', ['--days' => 3]));
        $this->assertEqualsCanonicalizing([null, 'incepxion'], DB::table('address_notes')->pluck('host_scope')->all());
    }

    public function test_S_368c_13_the_other_loop_commands_accept_the_company(): void
    {
        $this->twoCompanies();
        foreach (['order-encode:compare', 'order-encode:forbeast-resume', 'night:astra-tick', 'telesms:orders-resume'] as $command) {
            $this->assertSame(0, Artisan::call($command, ['--company' => 'incepxion']), $command);
        }
        $this->assertSame(0, Artisan::call('night:import', ['kind' => 'macro', 'slot' => '1', '--company' => 'incepxion']));
    }

    public function test_S_368c_5_q3_company_refuses_an_inactive_company(): void
    {
        $this->twoCompanies();
        $this->inactiveThird();

        $this->assertSame(1, Artisan::call('telesms:orders-recheck-skipped', ['--company' => 'third']));
        $this->assertStringContainsString('Company not active on this server: third.', Artisan::output());
        $this->assertSame(1, Artisan::call('order-encode:notes-build', ['--days' => 3, '--company' => 'third']));
        $this->assertSame([], DB::table('address_notes')->pluck('id')->all());
        $this->assertSame(0, Artisan::call('telesms:orders-recheck-skipped', ['--company' => 'incepxion']));
        $this->assertSame('likha', Company::current());
    }

    public function test_S_368c_5_the_macro_output_pages_migration_is_a_plain_create_and_rerun_safe(): void
    {
        $m = require base_path('database/migrations/2026_12_11_368320_create_macro_output_pages_table.php');
        $m->up(); // already made by the test database: nothing happens
        $this->assertSame(['macro_output_id', 'page_id', 'host_scope', 'created_at'], Schema::getColumnListing('macro_output_pages'));
        $this->assertContains('macro_output_pages_page_id_index', array_column(Schema::getIndexes('macro_output_pages'), 'name'));
        $this->assertFalse(Schema::hasColumn('macro_output', 'page_id')); // macro_output itself is not altered

        $m->down();
        $this->assertFalse(Schema::hasTable('macro_output_pages'));
        $m->up();
        $m->up();
        $this->assertTrue(Schema::hasTable('macro_output_pages'));
    }

    public function test_migrations_are_rerun_safe_and_widen_with_one_statement(): void
    {
        $notes = require base_path('database/migrations/2026_12_11_368310_add_host_scope_to_notes_cards_and_download_logs.php');
        $night = require base_path('database/migrations/2026_12_11_372100_add_host_scope_to_night_run_steps.php');

        $notes->up();
        $night->up();

        foreach (['address_notes', 'card_statements', 'downloaded_macro_output_logs', 'night_run_steps'] as $t) {
            $this->assertTrue(Schema::hasColumn($t, 'host_scope'), $t);
            $this->assertContains($t . '_host_scope_index', array_column(Schema::getIndexes($t), 'name'), $t);
        }
        $names = array_column(Schema::getIndexes('address_notes'), 'name');
        $this->assertContains('address_notes_key_company_unique', $names);
        $this->assertNotContains('address_notes_key_unique', $names);
        $this->assertContains('night_run_steps_night_date_kind_company_unique', array_column(Schema::getIndexes('night_run_steps'), 'name'));

        $this->assertSame('ALTER TABLE `address_notes` DROP INDEX `address_notes_key_unique`, ADD UNIQUE `address_notes_key_company_unique` (`written_key`, `host_key`)',
            $notes->swapSql('address_notes', 'address_notes_key_unique', 'address_notes_key_company_unique', ['written_key', 'host_key']));

        // Down and up again: back to today's key, then widened again.
        $notes->down();
        $this->assertContains('address_notes_key_unique', array_column(Schema::getIndexes('address_notes'), 'name'));
        $this->assertFalse(Schema::hasColumn('card_statements', 'host_scope'));
        $notes->up();
        $this->assertContains('address_notes_key_company_unique', array_column(Schema::getIndexes('address_notes'), 'name'));
    }
}
