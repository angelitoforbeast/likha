<?php

namespace Tests\Feature\Company\S382;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\PancakePsid\PancakePsidTestCase;

/**
 * Spec 382: the Pancake tables of PancakePsidTestCase, with pancake_id unique on both columns as in production, plus the
 * real ad_catalog migrations (page_id and host_scope included).
 */
abstract class PancakeAutoMapTestCase extends PancakePsidTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('pancake_id', function (Blueprint $t) {
            $t->unique('pancake_page_id');
            $t->unique('pancake_page_name');
        });
    }

    protected function migrationPaths(): array
    {
        return array_merge(parent::migrationPaths(), [
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_11_369450_add_page_id_and_host_scope_to_ad_tables.php',
        ]);
    }

    /** One ad_catalog row (one ad) of page $pageId named $pageName. */
    protected function ad(string $pageId, ?string $pageName, ?int $id = null): void
    {
        static $n = 0;
        $n++;
        DB::table('ad_catalog')->insert(($id !== null ? ['id' => $id] : []) + [
            'ad_id' => 'ad-' . $n . '-' . uniqid(), 'page_id' => $pageId, 'page_name' => $pageName,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function conversation(string $pageId, string $name = 'Buyer'): void
    {
        DB::table('pancake_conversations')->insert(['pancake_page_id' => $pageId, 'full_name' => $name . ' ' . uniqid(),
            'customers_chat' => '0917 123 4567', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, string> page id => page name of every pancake_id row */
    protected function mappings(): array
    {
        return DB::table('pancake_id')->orderBy('pancake_page_id')->pluck('pancake_page_name', 'pancake_page_id')
            ->mapWithKeys(fn ($v, $k) => [(string) $k => $v])->all();
    }
}
