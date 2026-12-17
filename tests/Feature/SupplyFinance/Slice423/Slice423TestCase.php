<?php

namespace Tests\Feature\SupplyFinance\Slice423;

use Illuminate\Support\Facades\DB;
use Tests\Feature\SupplyFinance\SupplyFinanceTestCase;

/**
 * Spec 423 tests: the Supply Finance test base plus supply_item_settings (its real migrations, then 423's pcs_per_box).
 * Every supplier, item, name and amount here is made up.
 */
abstract class Slice423TestCase extends SupplyFinanceTestCase
{
    public const ITEM_MIGRATIONS = [
        '2026_04_23_000002_create_supply_item_settings_table.php',
        '2026_04_23_000003_add_lifecycle_override_to_supply_item_settings.php',
        '2026_04_24_000001_add_class_override_to_supply_item_settings.php',
        '2026_10_02_100300_add_palugit_override_to_supply_item_settings.php',
        '2026_12_17_423000_add_pcs_per_box_to_supply_item_settings.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ITEM_MIGRATIONS as $file) {
            (require database_path("migrations/$file"))->up();
        }
    }

    /** A supply_item_settings row with pcs/box. */
    protected function pcs(string $itemName, ?int $pcs, array $over = []): int
    {
        return (int) DB::table('supply_item_settings')->insertGetId(array_merge([
            'item_name' => $itemName, 'pcs_per_box' => $pcs, 'created_at' => now(), 'updated_at' => now(),
        ], $over));
    }

    /** The page's line rows (SupplyLines arrays). */
    protected function rows($res): array
    {
        return $res->viewData('txRows');
    }

    /** [record => payment label] of the page's rows (one entry per record; every line of an order has the same). */
    protected function labels($res): array
    {
        $out = [];
        foreach ($this->rows($res) as $r) {
            if ($r['kind'] === 'payment') continue;
            $out[$r['order_id']] = $r['payment_label'];
        }
        ksort($out);   // by order id (the page is newest first)

        return $out;
    }

    /** The label of one order on the page. */
    protected function labelOf($res, int $orderId): ?string
    {
        return $this->labels($res)[$orderId] ?? null;
    }
}
