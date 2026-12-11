<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once dirname(__DIR__, 2) . '/368b/B/SliceBTestCase.php';

use App\Services\OrderEncode\LocationList;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bB\SliceBTestCase;
use Tests\Feature\OrderEncode\Fixtures;

/**
 * Spec 368c slice 3 (order encode, address notes, night run, TeleSMS, card statements): the 368b slice B database (every
 * migration that runs on sqlite, so this slice's migrations too), the server's company likha, Shop L likha's page and
 * Shop I incepxion's. twoCompanies() is called by each test that needs the second company; without it the server has one.
 */
abstract class SliceS3TestCase extends SliceBTestCase
{
    protected string $addressFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->addressFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'slice368c-addr-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($this->addressFile, Fixtures::fileText());
        $this->app->instance(LocationList::class, new LocationList($this->addressFile));
    }

    protected function tearDown(): void
    {
        @unlink($this->addressFile);
        parent::tearDown();
    }

    /** The SQL statements $work sends (the one-company "nothing changes" checks). */
    protected function sqlOf(callable $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
        } finally {
            DB::disableQueryLog();
        }

        return array_map(fn ($q) => $q['query'], DB::getQueryLog());
    }

    protected function as(string $co, callable $work): mixed
    {
        return Company::as($co, $work);
    }

    /** An order of $page that staff corrected today (a HISTORICAL LOGS place line), its written place in the extracted details. */
    protected function staffFixed(string $page, string $brgy = 'Lahug', array $over = []): int
    {
        $at = now('Asia/Manila')->format('Y-m-d H:i:s');

        return $this->order($page, $over + [
            'ts_date' => now('Asia/Manila')->toDateString(),
            'PROVINCE' => 'CEBU', 'CITY' => 'CEBU-CITY', 'BARANGAY' => 'LAHUG',
            'extracted_details' => "- Name: Maria Santos\n- Phone Number: 09171234567\n- Province: Cebu\n- City: Cebu City\n- Brgy: {$brgy}\n- Address: Blk 5",
            'HISTORICAL LOGS' => "{$at}|Staff Juan|BARANGAY|LAHOG|LAHUG",
        ]);
    }
}
