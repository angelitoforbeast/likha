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
        $this->assertSame(209, count($catalog));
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

    public function test_the_counts_per_strategy(): void
    {
        $this->assertSame(['copy' => 139, 'host' => 39, 'map' => 6, 'special' => 13, 'skip' => 12], Catalog::counts());
    }
}
