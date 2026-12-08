<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Supply Finance link was visible to Marketing - OIC, but that role gets 404 on the page. Hide it. Access to
 * /finance/supply for anyone besides the CEO is now a per-user grant on the page itself. Only that one row changes.
 */
return new class extends Migration
{
    private const ROLE = 'Marketing - OIC';

    public function up(): void
    {
        $this->set(false);
    }

    public function down(): void
    {
        $this->set(true);
    }

    private function set(bool $visible): void
    {
        if (!Schema::hasTable('nav_links') || !Schema::hasTable('nav_link_role_visibility')) return;

        $id = DB::table('nav_links')->where('key', 'supply_finance')->value('id');
        if (!$id) return;

        DB::table('nav_link_role_visibility')
            ->where('nav_link_id', $id)->where('role', self::ROLE)
            ->update(['is_visible' => $visible, 'updated_at' => now()]);
    }
};
