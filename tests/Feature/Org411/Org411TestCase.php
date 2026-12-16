<?php

namespace Tests\Feature\Org411;

use App\Models\User;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Org389\Org389TestCase;

require_once __DIR__ . '/../Org389/Org389TestCase.php';

/**
 * Spec 411 tests: the spec 389 base (two active companies, Incepxion the server's, Likha the second; Facebook pages in
 * the page settings) plus orders (macro_output and its company rows, macro_output_pages, as on the servers), so a company
 * has pages without a Facebook page id. Every name and id is made up.
 */
abstract class Org411TestCase extends Org389TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->date('ts_date')->nullable();
            $t->index('ts_date');
        });
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_11_368320_create_macro_output_pages_table.php']]);
        OrderPages::flush();
    }

    /** $n orders of page $page for company $co on $day (inside the grid's 30 days by default). */
    protected function orders(?string $page, int $n, string $co = 'likha', string $day = '2026-12-10'): void
    {
        for ($i = 0; $i < $n; $i++) {
            $id = DB::table('macro_output')->insertGetId(['PAGE' => $page, 'ts_date' => $day]);
            DB::table('macro_output_pages')->insert(['macro_output_id' => $id, 'page_id' => null, 'host_scope' => Company::hostValue($co), 'created_at' => now()]);
        }
        Cache::flush(); // the grid keeps its order counts 10 minutes
    }

    /** Likha: two Facebook pages, two order pages without an id, and junk; Incepxion: one of each. */
    protected function pages(): void
    {
        $this->fbPage('Alpha FB', '1002');
        $this->fbPage('alpha fb', '1001'); // a second id for the same page (another spelling)
        $this->fbPage('Beta FB', '1003');
        $this->fbPage('Their FB', '2001', 'incepxion');
        $this->orders('Shop Walang ID', 6);
        $this->orders('  shop walang id ', 2); // the same page, another spelling: one entry (the most used spelling)
        $this->orders('Testosterone Plus', 5);
        $this->orders('Alpha FB', 9); // has a Facebook id: listed once, with it
        // Junk: blank, no letter or digit, test rows, placeholders, too few orders, outside the 30 days, another company's.
        $this->orders('', 9);
        $this->orders('   ', 9);
        $this->orders(null, 9);
        $this->orders('--', 9);
        $this->orders('TEST PAGE', 9);
        $this->orders('test2', 9);
        $this->orders('Dummy Shop', 9);
        $this->orders('Page 12345', 9);
        $this->orders('Page (no page id)', 9);
        $this->orders('Rare Typo', 4);
        $this->orders('Old Shop', 9, 'likha', '2026-10-01');
        $this->orders('Incepxion Shop', 7, 'incepxion');
    }

    /** CEO, a Manager box, team boxes A and B under it with a staff each; returns [ceo, manager, staffA, staffB, a, b, m]. */
    protected function teams(): array
    {
        $ceo = $this->person('likha', 'CEO');
        $manager = $this->person('likha', 'Data Encoder - OIC', name: 'Mona Manager');
        $staffA = $this->person('likha', 'Marketing', name: 'Ana Staff');
        $staffB = $this->person('likha', 'Marketing', name: 'Ben Staff');
        $this->w($ceo, 'PUT', 'chart/roles', ['roles' => ['CEO' => 'ceo', 'Data Encoder - OIC' => 'manager', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff']])->assertOk();
        $top = $this->box($ceo, 'CEO');
        $this->fill($ceo, $top, $ceo);
        $m = $this->box($ceo, 'Manager', $top);
        $this->level($ceo, $m, 'manager')->assertOk();
        $this->fill($ceo, $m, $manager);
        $a = $this->box($ceo, 'Team A', $m);
        $b = $this->box($ceo, 'Team B', $top); // outside the Manager's part
        $sa = $this->box($ceo, 'Staff A', $a);
        $sb = $this->box($ceo, 'Staff B', $b);
        $this->fill($ceo, $sa, $staffA);
        $this->fill($ceo, $sb, $staffB);

        return [$ceo, $manager, $staffA, $staffB, $a, $b, $m];
    }

    protected function names(array $pages): array
    {
        return array_column($pages, 'name');
    }
}
