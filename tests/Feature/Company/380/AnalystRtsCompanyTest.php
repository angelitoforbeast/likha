<?php

namespace Tests\Feature\Company\S380;

use App\Services\AnalystRts;
use App\Services\AnalystRtsDaily;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 380 (found in review): the analyst RTS rows (page_settings, provider "analyst") are read for the viewer's company
 * only (PageRows: host_scope, NULL = the server's default company), and the key prefixes are read as prefixes: the `_` of
 * "rts_pct:" is escaped, so the (provider, key, active) index range stops at the prefix instead of "rts" (every rts_day: row).
 */
class AnalystRtsCompanyTest extends JntCompanyTestCase
{
    private function row(string $page, string $key, string $value, bool $active, ?string $host, string $at = '2026-12-14 08:00:00'): void
    {
        DB::table('page_settings')->insert(['page_name' => $page, 'provider' => AnalystRts::PROVIDER, 'key' => $key, 'value' => $value,
            'active' => $active, 'is_secret' => false, 'host_scope' => $host, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function seedRows(): void
    {
        $this->twoCompanies();
        // A shared channel name: both companies keep "Shop S", each with its own analyst RTS.
        $this->row('Shop S', 'rts_pct:soap', '20', true, null);
        $this->row('Shop S', 'rts_reason:soap', 'likha reason', true, null);
        $this->row('Shop S', 'rts_pct:soap', '15', false, null);
        $this->row('Shop S', 'rts_pct:soap', '40', true, 'incepxion');
        $this->row('Shop S', 'rts_reason:soap', 'incepxion reason', true, 'incepxion');
        $this->row('Shop S', 'rts_pct:soap', '45', false, 'incepxion');
        $this->row('Shop I', 'rts_pct:lotion', '30', true, 'incepxion');
        $this->row('Shop L', 'rtsXpct:soap', '99', true, null);   // not a "rts_pct:" key: the `_` is not a wildcard
        $this->row('Shop L', 'rtsXpct:soap', '98', false, null);
        $day = json_encode(['d' => '2026-12-14', 'est' => 12.5]);
        $this->row('Shop S', 'rts_day:soap', $day, true, null);
        $this->row('Shop S', 'rts_day:soap', json_encode(['d' => '2026-12-14', 'est' => 50.5]), true, 'incepxion');
    }

    public function test_S_380_8_analyst_rts_is_read_for_the_viewers_company_only(): void
    {
        $this->seedRows();

        $likha = Company::as('likha', fn () => (new AnalystRts())->all());
        $this->assertSame(['shop s||soap'], array_keys($likha));
        $this->assertSame([20.0, 'likha reason', 15.0], [$likha['shop s||soap']['pct'], $likha['shop s||soap']['reason'], $likha['shop s||soap']['prev']]);

        $incx = Company::as('incepxion', fn () => (new AnalystRts())->all());
        $this->assertEqualsCanonicalizing(['shop s||soap', 'shop i||lotion'], array_keys($incx));
        $this->assertSame([40.0, 'incepxion reason', 45.0], [$incx['shop s||soap']['pct'], $incx['shop s||soap']['reason'], $incx['shop s||soap']['prev']]);
    }

    public function test_S_380_8_daily_accuracy_rows_are_the_viewers_company_only(): void
    {
        $this->seedRows();
        $read = new \ReflectionMethod(AnalystRtsDaily::class, 'dayRowsSince');
        $since = \Carbon\Carbon::parse('2026-12-14 00:00:00', 'Asia/Manila');

        $likha = Company::as('likha', fn () => $read->invoke(new AnalystRtsDaily(), $since));
        $this->assertSame(12.5, $likha['shop s||soap']['2026-12-14']['est']);
        $incx = Company::as('incepxion', fn () => $read->invoke(new AnalystRtsDaily(), $since));
        $this->assertSame(50.5, $incx['shop s||soap']['2026-12-14']['est']);
    }

    public function test_S_380_8_the_analyst_reads_use_an_escaped_key_prefix(): void
    {
        $this->seedRows();
        DB::flushQueryLog();
        DB::enableQueryLog();
        Company::as('likha', fn () => (new AnalystRts())->all());
        Company::as('likha', fn () => (new AnalystRtsDaily())->recent());
        $reads = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'from "page_settings"')));
        $this->assertNotEmpty($reads);
        foreach ($reads as $q) {
            $likes = array_values(array_filter($q['bindings'], fn ($b) => is_string($b) && str_ends_with($b, '%')));
            $this->assertNotEmpty($likes, 'every analyst read names its key prefix: ' . $q['query']);
            foreach ($likes as $b) $this->assertMatchesRegularExpression('/^rts\\\\_(?:pct|reason|day):%$/', $b);
        }
    }
}
