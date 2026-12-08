<?php

namespace Tests\Feature\SupplyFinance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The four 364 migrations: idempotent, and down() undoes each one (newest first). */
class MigrationsTest extends SupplyFinanceTestCase
{
    private const OWN = [
        '2026_12_08_364000_create_supply_finance_logs_table.php',
        '2026_12_08_364100_add_soft_delete_to_supply_orders_and_payments.php',
        '2026_12_08_364200_add_order_files_to_supply_payment_receipts.php',
        '2026_12_08_364300_hide_supply_finance_nav_link_from_marketing_oic.php',
    ];

    private function runMigration(string $file, string $dir): void
    {
        (require database_path("migrations/$file"))->{$dir}();
    }

    private function oicVisible(): bool
    {
        $id = DB::table('nav_links')->where('key', 'supply_finance')->value('id');

        return (bool) DB::table('nav_link_role_visibility')->where('nav_link_id', $id)->where('role', 'Marketing - OIC')->value('is_visible');
    }

    public function test_up_twice_is_harmless(): void
    {
        foreach (self::OWN as $file) {
            $this->runMigration($file, 'up');
        }

        $this->assertTrue(Schema::hasTable('supply_finance_logs'));
        $this->assertTrue(Schema::hasColumns('supply_orders', ['deleted_at', 'deleted_by']));
        $this->assertTrue(Schema::hasColumns('supply_payments', ['deleted_at', 'deleted_by']));
        $this->assertTrue(Schema::hasColumns('supply_payment_receipts', ['supply_order_id', 'uploaded_by']));
        $this->assertFalse($this->oicVisible());
    }

    public function test_down_in_reverse_order_restores_the_base_schema(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid);
        $pid = $this->payment($sid);
        $this->orderFile($oid);
        $this->receipt($pid);
        DB::table('supply_orders')->where('id', $oid)->update(['deleted_at' => now()]);

        foreach (array_reverse(self::OWN) as $file) {
            $this->runMigration($file, 'down');
        }

        $this->assertFalse(Schema::hasTable('supply_finance_logs'));
        $this->assertFalse(Schema::hasColumn('supply_orders', 'deleted_at'));
        $this->assertFalse(Schema::hasColumn('supply_payments', 'deleted_by'));
        $this->assertFalse(Schema::hasColumn('supply_payment_receipts', 'supply_order_id'));
        $this->assertFalse(Schema::hasColumn('supply_payment_receipts', 'uploaded_by'));
        $this->assertTrue($this->oicVisible());
        // The order comes back (no deleted_at any more); its report row is gone, the payment receipt stays.
        $this->assertSame(1, DB::table('supply_orders')->count());
        $this->assertSame(1, DB::table('supply_payment_receipts')->count());
        $this->assertSame($pid, (int) DB::table('supply_payment_receipts')->value('supply_payment_id'));

        // And down twice is harmless too; then up again works.
        foreach (array_reverse(self::OWN) as $file) {
            $this->runMigration($file, 'down');
        }
        foreach (self::OWN as $file) {
            $this->runMigration($file, 'up');
        }
        $this->assertTrue(Schema::hasColumn('supply_payment_receipts', 'supply_order_id'));
    }

    public function test_a_payment_receipt_still_cascades_with_its_payment_and_an_order_file_with_its_order(): void
    {
        DB::statement('PRAGMA foreign_keys = ON');
        $sid = $this->supplier();
        $oid = $this->order($sid);
        $pid = $this->payment($sid);
        $this->orderFile($oid);
        $this->receipt($pid);

        DB::table('supply_payments')->where('id', $pid)->delete();
        DB::table('supply_orders')->where('id', $oid)->delete();

        $this->assertSame(0, DB::table('supply_payment_receipts')->count());
    }
}
