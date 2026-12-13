<?php

namespace Tests\Feature\Company\S368d\M;

require_once __DIR__ . '/../../368b/D/JntCompanyTestCase.php';

use App\Support\Company;
use Illuminate\Support\Facades\Exceptions;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

/**
 * Spec 368d release review: Company::forEachActive reports a company's failure (its stack trace, through the exception
 * handler) next to the COMPANY_RUN_FAILED log line, and goes on with the next company (chatblast:auto,
 * botcake:accounts-check).
 */
class ForEachActiveReportTest extends JntCompanyTestCase
{
    public function test_368d_m_a_failing_company_is_reported_and_the_next_still_runs(): void
    {
        $this->twoCompanies();
        Exceptions::fake();
        $ran = [];
        Company::forEachActive(function (string $co) use (&$ran) {
            $ran[] = $co;
            if ($co === 'likha') throw new \RuntimeException('likha pass failed');
        });

        $this->assertSame(['likha', 'incepxion'], $ran);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'likha pass failed');
    }
}
