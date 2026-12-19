<?php

namespace Tests\Feature\CompanyMove;

use App\Support\CompanyMove\Catalog;
use App\Support\CompanyMove\JsonRemaps;
use App\Support\CompanyMove\Rows;
use Illuminate\Support\Facades\DB;

/** Spec 372 S-372.A: the catalog is the schema, every table and every id-like column classified. */
class CatalogTest extends MoveTestCase
{
    private function schemaTables(): array
    {
        return collect($this->tgt()->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))
            ->pluck('name')->sort()->values()->all();
    }

    public function test_every_table_of_the_schema_is_in_the_catalog_and_nothing_else(): void
    {
        $catalog = array_keys(Catalog::tables());
        sort($catalog);
        $this->assertSame($this->schemaTables(), $catalog);
        $this->assertSame(217, count($catalog)); // 412: + booking_services, booking_staff, staff_hours, appointments, appointment_fields; 419: + org_change_logs; 444: + appointment_history
    }

    public function test_every_id_like_column_is_an_id_or_listed_as_not_ours(): void
    {
        $missing = [];
        foreach (Catalog::tables() as $table => [$strategy, , $ids, $opts]) {
            $info = collect($this->tgt()->select('pragma table_info("' . $table . '")'));
            $cols = $info->pluck('name')->all();
            $ints = $info->filter(fn ($c) => str_contains(strtolower((string) $c->type), 'int'))->pluck('name')->all();
            foreach (array_merge(array_keys($ids), $opts['keep'] ?? [], $opts['skip_on'] ?? [], array_keys($opts['json'] ?? []), $opts['enc'] ?? [], $opts['pages'] ?? [], $opts['page_ids'] ?? []) as $c) {
                $this->assertContains($c, $cols, "$table.$c is in the catalog but not in the table");
            }
            if ($strategy === 'skip') continue;
            foreach ($ints as $c) {
                if ($c === (Catalog::pk($table) ?? '') || !preg_match('/(_id|_by|_of)$/', $c)) continue;
                if (!isset($ids[$c]) && !in_array($c, $opts['keep'] ?? [], true)) {
                    $missing[] = "$table.$c";
                }
            }
        }
        $this->assertSame([], $missing, 'Id-like columns that are neither remapped nor listed as not ours');
    }

    public function test_every_referenced_table_and_remap_exists(): void
    {
        $tables = Catalog::tables();
        foreach ($tables as $table => [, , $ids, $opts]) {
            foreach ($ids as $col => $ref) $this->assertArrayHasKey($ref, $tables, "$table.$col points at $ref");
            foreach ($opts['json'] ?? [] as $col => $fn) $this->assertTrue(method_exists(JsonRemaps::class, $fn), "JsonRemaps::$fn");
            foreach ($opts['rows'] ?? [] as $fn) $this->assertTrue(method_exists(Rows::class, $fn), "Rows::$fn");
            $this->assertContains($tables[$table][0], Catalog::STRATEGIES);
        }
    }

    /**
     * Spec 368c-368e: a table with host_scope says its company there (NULL = the server's own). A moved row must say the
     * moved company, so every such table is a host table, except the ones the tool never copies and macro_output_pages
     * (OrderRows writes it with the orders, always with the company).
     */
    public function test_every_table_with_host_scope_gets_the_moved_company_on_a_moved_row(): void
    {
        // 368l/368m gave the page-level tables host_scope (page_item_settings, page_day_*, cpp_snapshots, ...); the Catalog
        // copies them, and the mapper stamps every table that has the column, whatever its strategy
        $ctx = new \App\Support\CompanyMove\Context('likha');
        $mapper = new \App\Support\CompanyMove\Mapper($ctx);
        $wrong = [];
        $n = 0;
        foreach (Catalog::tables() as $table => [$strategy]) {
            $cols = collect($this->tgt()->select('pragma table_xinfo("' . $table . '")'))->pluck('name')->all();
            if (!in_array('host_scope', $cols, true) || $strategy === 'skip' || $table === 'macro_output_pages' || Catalog::mapped($table)
                || isset(Catalog::get($table)[3]['keep_moved'])) continue;
            $n++;
            $src = array_fill_keys(array_diff($cols, ['host_scope']), null);
            $pk = Catalog::pk($table);
            if ($pk !== null) $src[$pk] = 7;
            $own = $mapper->map($table, ['host_scope' => null] + $src);
            $other = $mapper->map($table, ['host_scope' => 'incepxion'] + $src);
            if (($own['host_scope'] ?? null) !== 'likha' || $other !== null) $wrong[] = "$table ($strategy)";
        }
        $this->assertGreaterThan(20, $n);
        $this->assertSame([], $wrong);
    }

    /** The settings marking lists every key the code keeps per company (CompanySetting::KEYS and PREFIXES), as company. */
    public function test_the_settings_marking_lists_every_per_company_key(): void
    {
        $marks = \App\Support\CompanyMove\Settings::classified();
        foreach ([...\App\Support\CompanySetting::KEYS, ...array_map(fn ($p) => $p . '*', \App\Support\CompanySetting::PREFIXES)] as $k) {
            $this->assertSame('company', $marks[$k] ?? null, "$k is per company in the code but not marked company");
        }
    }

    public function test_the_counts_per_strategy(): void
    {
        $this->assertSame(['copy' => 116, 'host' => 71, 'map' => 5, 'special' => 13, 'skip' => 12], Catalog::counts()); // 444: copy + appointment_history
    }
}
