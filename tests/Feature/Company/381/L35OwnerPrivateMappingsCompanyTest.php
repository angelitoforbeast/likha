<?php

namespace Tests\Feature\Company\S381;

use App\Http\Controllers\OwnerPrivateController;
use App\Services\OwnerPrivate\SummaryDays;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 381 L35: /owner/private/item-summary keys its J&T days on the company's own sender mappings (another company's
 * mapping neither shows nor resets them), and /owner/private/daily/data counts the company's own parcels on its own
 * pages (the L4 pattern), also when both companies ship under one sender name.
 */
class L35OwnerPrivateMappingsCompanyTest extends JntCompanyTestCase
{
    private function print(string $co): string
    {
        return Company::as($co, function () use ($co) {
            $m = new \ReflectionMethod(SummaryDays::class, 'mappingsPrint');

            return $m->invoke(new SummaryDays($co));
        });
    }

    /** @return array<string, int> "page||item||cod" => total */
    private function daily(string $co): array
    {
        return Company::as($co, fn () => OwnerPrivateController::dailyJntQuery('2026-11-01', '2026-12-31')->get()
            ->mapWithKeys(fn ($r) => [$r->page_key . '||' . $r->item_key => (int) $r->total])->all());
    }

    public function test_S_381_1_L35_item_summary_jnt_days_follow_own_mappings_only(): void
    {
        $this->twoCompanies();
        $likha = $this->print('likha');
        $incepxion = $this->print('incepxion');

        $this->senderOf('Shop I2', 'New Incepxion Sender');
        $this->assertSame($likha, $this->print('likha'), 'another company\'s new mapping leaves likha\'s J&T days as they are');
        $this->assertNotSame($incepxion, $this->print('incepxion'), 'the company\'s own new mapping renews its J&T days');
    }

    public function test_S_381_1_L35_daily_data_counts_own_parcels_on_own_pages(): void
    {
        $this->twoCompanies();
        $this->senderOf('Shop L', 'Same Sender');
        $this->senderOf('Shop I', 'Same Sender');
        $this->jnt('Same Sender', ['host_scope' => null, 'status' => 'Delivered', 'item_name' => 'SOAP']);
        $this->jnt('Same Sender', ['host_scope' => 'incepxion', 'status' => 'Delivered', 'item_name' => 'SOAP']);
        $this->jnt('Same Sender', ['host_scope' => 'incepxion', 'status' => 'Returned', 'item_name' => 'SOAP']);

        $this->assertSame(['shop l||soap' => 1], $this->daily('likha'));
        $this->assertSame(['shop i||soap' => 2], $this->daily('incepxion'));
    }

    public function test_S_381_3_L35_one_company_reads_every_mapping_and_parcel(): void
    {
        $this->pageOf('Shop L', 'likha');
        $this->senderOf('Shop L', 'Same Sender');
        $this->jnt('Same Sender', ['host_scope' => null, 'item_name' => 'SOAP']);
        $this->jnt('Same Sender', ['host_scope' => null, 'item_name' => 'SOAP']);
        DB::enableQueryLog();
        $this->assertSame(['shop l||soap' => 2], $this->daily('likha'));
        $this->print('likha');
        $this->assertStringNotContainsString('host_scope', collect(DB::getQueryLog())->pluck('query')->implode("\n"));
    }
}
