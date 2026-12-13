<?php

namespace Tests\Feature\Company\Slice368dD;

require_once dirname(__DIR__, 2) . '/368b/B/SliceBTestCase.php';

use App\Support\Company;
use Google\Service\Sheets;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bB\SliceBTestCase;

/**
 * Spec 368d slice D (sheet groups, import settings, imported rows, the imports): the 368b slice B database (every
 * migration that runs on sqlite, this slice's too), the server's company likha, Shop L likha's page and Shop I
 * incepxion's. twoCompanies() is called by each test that needs the second company; without it the server has one.
 */
abstract class SliceDTestCase extends SliceBTestCase
{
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

    /** A row of $table written as $co would write it (host_scope NULL for the server's company). */
    protected function rowOf(string $table, string $co, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values + Company::hostColumns($co) + ['created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * A fake Google Sheets client whose values->get returns $rows and whose batchUpdate records what was written (the
     * ranges marked DONE) in $written.
     */
    protected function fakeSheets(array $rows, array &$written, array &$read): Sheets
    {
        $values = new class($rows, $written, $read) {
            public function __construct(private array $rows, private array &$written, private array &$read) {}

            public function get($id, $range)
            {
                $this->read[] = $id . '|' . $range;

                return new \Google_Service_Sheets_ValueRange(['values' => $this->rows]);
            }

            public function batchUpdate($id, $body)
            {
                foreach ($body->getData() as $d) $this->written[] = $d->getRange();
            }
        };
        $sheets = new Sheets(new \Google_Client());
        $sheets->spreadsheets_values = $values;

        return $sheets;
    }
}
