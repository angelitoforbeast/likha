<?php

namespace Tests\Feature\SupplyFinance;

use App\Support\SupplyAccess;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 365 R1 and R5: the tab bar, who may open each tab, the New menu per level, and the Settings tab
 * (Access for the CEO, Activity log for Full and CEO).
 */
class RedesignTabsTest extends SupplyFinanceTestCase
{
    private function as(string $level)
    {
        return $level === 'ceo' ? $this->ceo() : $this->granted($level === 'none' ? null : $level);
    }

    public static function pageMatrix(): array
    {
        // [path, least level]; "{sid}" is a supplier made in the test.
        $pages = [
            'transactions' => ['/finance/supply', 'view'],
            'suppliers'    => ['/finance/supply/suppliers', 'view'],
            'stock-in'     => ['/finance/supply/stock-in', 'view'],
            'supplier'     => ['/finance/supply/{sid}', 'view'],
            'settings'     => ['/finance/supply/settings', 'full'],
            'log'          => ['/finance/supply/log', 'full'],
        ];
        $cases = [];
        foreach ($pages as $name => [$path, $need]) {
            foreach (['none', 'view', 'encode', 'full', 'ceo'] as $level) {
                $cases["$name as $level"] = [$path, $need, $level];
            }
        }

        return $cases;
    }

    #[DataProvider('pageMatrix')]
    public function test_each_tab_answers_by_level(string $path, string $need, string $level): void
    {
        $sid = $this->supplier();
        $rank = ['none' => 0, 'view' => 1, 'encode' => 2, 'full' => 3, 'ceo' => 4];
        $res = $this->actingAs($this->as($level))->get(str_replace('{sid}', (string) $sid, $path));

        if ($level === 'none') {
            $res->assertNotFound();
        } elseif ($rank[$level] < $rank[$need]) {
            $res->assertForbidden();
        } else {
            $res->assertOk();
        }
    }

    public function test_the_new_paths_are_supply_finance_pages_for_the_page_access_rule(): void
    {
        foreach (['/finance/supply/suppliers', '/finance/supply/stock-in', '/finance/supply/settings', '/finance/supply/log'] as $path) {
            $this->assertTrue(SupplyAccess::covers($path), $path);
        }
    }

    public static function activeTabs(): array
    {
        return [
            'transactions' => ['/finance/supply', 'transactions'],
            'suppliers'    => ['/finance/supply/suppliers', 'suppliers'],
            'stock-in'     => ['/finance/supply/stock-in', 'stock-in'],
            'settings'     => ['/finance/supply/settings', 'settings'],
            'log'          => ['/finance/supply/log', 'settings'],
            'supplier'     => ['/finance/supply/{sid}', 'suppliers'],
        ];
    }

    #[DataProvider('activeTabs')]
    public function test_every_page_shows_the_tab_bar_with_its_tab_marked(string $path, string $active): void
    {
        $sid = $this->supplier();
        $html = $this->actingAs($this->ceo())->get(str_replace('{sid}', (string) $sid, $path))->assertOk()->getContent();

        // The four tabs in order, each a real link.
        $this->assertMatchesRegularExpression(
            '#href="[^"]*/finance/supply"[^>]*data-tab-link="transactions".*href="[^"]*/finance/supply/suppliers"[^>]*data-tab-link="suppliers".*'
            . 'href="[^"]*/finance/supply/stock-in"[^>]*data-tab-link="stock-in".*href="[^"]*/finance/supply/settings"[^>]*data-tab-link="settings"#s',
            $html
        );
        $this->assertSame(1, preg_match_all('#data-tab-link="[^"]+"\s+aria-current="page"#', $html), 'one active top tab');
        $this->assertMatchesRegularExpression('#data-tab-link="' . preg_quote($active, '#') . '"\s+aria-current="page"#', $html);
    }

    public function test_settings_tab_is_shown_to_full_and_ceo_only(): void
    {
        foreach (['view' => false, 'encode' => false, 'full' => true, 'ceo' => true] as $level => $shown) {
            $res = $this->actingAs($this->as($level))->get('/finance/supply')->assertOk();
            $shown ? $res->assertSee('data-tab-link="settings"', false) : $res->assertDontSee('data-tab-link="settings"', false);
        }
        // A Full user's Settings tab opens the Activity log (Access is the CEO's).
        $this->actingAs($this->granted('full'))->get('/finance/supply')
            ->assertSee('href="' . url('/finance/supply/log') . '" data-tab-link="settings"', false);
    }

    public function test_the_new_menu_offers_what_the_level_allows(): void
    {
        $expect = [
            'view'   => [],
            'encode' => ['order', 'supplier'],
            'full'   => ['order', 'payment', 'supplier'],
            'ceo'    => ['order', 'payment', 'supplier'],
        ];
        foreach ($expect as $level => $items) {
            foreach (['/finance/supply', '/finance/supply/suppliers', '/finance/supply/stock-in'] as $path) {
                $res = $this->actingAs($this->as($level))->get($path)->assertOk();
                $items ? $res->assertSee('data-new-menu', false) : $res->assertDontSee('data-new-menu', false);
                foreach (['order', 'payment', 'supplier'] as $item) {
                    in_array($item, $items, true)
                        ? $res->assertSee('data-new="' . $item . '"', false)->assertSee('data-dialog="' . $item . '"', false)
                        : $res->assertDontSee('data-new="' . $item . '"', false)->assertDontSee('data-dialog="' . $item . '"', false);
                }
                // The forms post to the existing routes.
                if (in_array('order', $items, true)) $res->assertSee('action="' . route('finance.supply.orders.store') . '"', false);
                if (in_array('payment', $items, true)) $res->assertSee('action="' . route('finance.supply.payments.store') . '"', false);
                else $res->assertDontSee('action="' . route('finance.supply.payments.store') . '"', false);
            }
        }
    }

    public function test_the_opening_balance_field_is_for_full_and_ceo_only(): void
    {
        $this->actingAs($this->granted('encode'))->get('/finance/supply')->assertOk()->assertDontSee('name="opening_balance"', false);
        $this->actingAs($this->granted('full'))->get('/finance/supply')->assertOk()->assertSee('name="opening_balance"', false);
        $this->actingAs($this->ceo())->get('/finance/supply')->assertOk()->assertSee('name="opening_balance"', false);
    }

    public function test_settings_shows_access_to_the_ceo_and_the_log_to_full(): void
    {
        $staff = $this->granted('full');

        $this->actingAs($this->ceo())->get('/finance/supply/settings')->assertOk()
            ->assertSee('data-section="access"', false)
            ->assertSee('data-settings-link="access"', false)
            ->assertSee('data-settings-link="log"', false);

        $this->actingAs($staff)->get('/finance/supply/settings')->assertOk()
            ->assertSee('data-section="log"', false)
            ->assertDontSee('data-section="access"', false)
            ->assertDontSee('data-settings-link="access"', false);
    }

    public function test_the_log_url_keeps_its_name_and_renders_the_settings_log(): void
    {
        $this->assertSame(url('/finance/supply/log'), route('finance.supply.log'));
        $ceo = $this->ceo();
        $sid = $this->supplier(['name' => 'Sample Supplier A']);
        $this->actingAs($ceo)->put("/finance/supply/suppliers/$sid", ['name' => 'Sample Supplier A', 'notes' => 'note-in-log', 'opening_balance' => 1000]);

        $res = $this->actingAs($ceo)->get('/finance/supply/log')->assertOk()
            ->assertSee('data-section="log"', false)
            ->assertSee('note-in-log')
            ->assertDontSee('data-section="access"', false);
        $this->assertMatchesRegularExpression('#data-settings-link="log"\s+aria-current="page"#', $res->getContent());
    }

    public function test_writes_still_refuse_what_the_level_does_not_allow(): void
    {
        $sid = $this->supplier();
        $oid = $this->order($sid, 'ordered');

        $this->actingAs($this->granted('view'))->post("/finance/supply/orders/$oid/deliver")->assertForbidden();
        $this->actingAs($this->granted('encode'))->post('/finance/supply/payments', ['supplier_id' => $sid, 'amount' => 5, 'paid_date' => '2026-11-12'])->assertForbidden();
        $this->actingAs($this->granted('full'))->post('/finance/supply/access', ['user_id' => $this->person()->id, 'level' => 'view'])->assertForbidden();
    }
}
