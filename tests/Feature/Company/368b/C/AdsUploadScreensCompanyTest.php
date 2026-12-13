<?php

namespace Tests\Feature\Company\C368b;

require_once __DIR__ . '/TwoCompanies.php';

use App\Http\Controllers\AdsManagerController;
use App\Http\Controllers\AdsViewController;
use App\Http\Controllers\FromAdsManagerController;
use App\Http\Controllers\OfflineAdController;
use App\Http\Controllers\PaymentActivityController;
use App\Models\User;
use App\Support\Company;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Feature\Company\CompanyTestCase;

/**
 * Spec 368b slice C, the uploaded ads screens: payment activity, offline ads (campaign view, ads manager, ad sets), the
 * old ads_managers upload and the ads/orders matrix. S-368b.1 lists, S-368b.2 direct access, S-368b.4 one company.
 * Shop L is likha (the server's default company), Shop I incepxion. Controllers are called directly (their view data).
 */
class AdsUploadScreensCompanyTest extends CompanyTestCase
{
    use TwoCompanies;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('payment_activity_ads_manager', function (Blueprint $t) {
            $t->id();
            $t->date('date')->nullable();
            $t->string('transaction_id')->nullable();
            $t->decimal('amount', 12, 2)->nullable();
            $t->string('ad_account')->nullable();
            $t->string('payment_method')->nullable();
            $t->string('source_filename')->nullable();
            $t->string('import_batch_id')->nullable();
            $t->text('remarks_1')->nullable();
            $t->text('remarks_2')->nullable();
            $t->string('host_scope', 20)->nullable();
            $t->timestamps();
        });
        Schema::create('ad_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('ad_account_id');
            $t->string('name');
            $t->boolean('active')->default(true);
            $t->string('host_scope', 20)->nullable();
            $t->timestamps();
        });
        Schema::create('offline_ads', function (Blueprint $t) {
            $t->id();
            $t->string('reporting_starts', 10)->nullable();
            $t->string('campaign_name')->nullable();
            $t->string('adset_name')->nullable();
            $t->string('campaign_id')->nullable();
            $t->string('ad_id')->nullable();
            $t->string('amount_spent')->nullable();
            foreach (['impressions', 'messages', 'budget', 'ad_delivery', 'reach', 'hook_rate', 'hold_rate'] as $c) $t->string($c)->nullable();
            $t->string('host_scope', 20)->nullable();
            $t->timestamps();
        });
        Schema::create('ads_managers', function (Blueprint $t) {
            $t->id();
            $t->string('reporting_starts')->nullable();
            $t->string('page')->nullable();
            $t->string('amount_spent')->nullable();
            $t->string('impressions')->nullable();
            $t->string('cpm')->nullable();
            $t->string('cpi')->nullable();
            $t->timestamps();
        });
        Schema::create('likha_orders', function (Blueprint $t) {
            $t->id();
            $t->string('page_name')->nullable();
            $t->string('date')->nullable();
            $t->timestamps();
        });
        DB::table('payment_activity_ads_manager')->insert([
            ['date' => '2026-12-01', 'transaction_id' => 'tL', 'amount' => 100, 'ad_account' => '111', 'payment_method' => 'Visa L', 'host_scope' => null],
            ['date' => '2026-12-01', 'transaction_id' => 'tI', 'amount' => 40, 'ad_account' => '222', 'payment_method' => 'Visa I', 'host_scope' => 'incepxion'],
        ]);
        DB::table('offline_ads')->insert([
            ['reporting_starts' => '2026-12-01', 'campaign_name' => 'Camp L', 'adset_name' => 'Set L', 'host_scope' => null],
            ['reporting_starts' => '2026-12-01', 'campaign_name' => 'Camp I', 'adset_name' => 'Set I', 'host_scope' => 'incepxion'],
        ]);
        DB::table('ads_managers')->insert([
            ['reporting_starts' => '2026-12-01', 'page' => 'Shop L', 'amount_spent' => '100', 'impressions' => '1000'],
            ['reporting_starts' => '2026-12-01', 'page' => 'Shop I', 'amount_spent' => '50', 'impressions' => '500'],
        ]);
        DB::table('likha_orders')->insert([['page_name' => 'Shop L', 'date' => '2026-12-01'], ['page_name' => 'Shop I', 'date' => '2026-12-01']]);
    }

    private function signIn(string $co, string $role = 'CEO'): User
    {
        $u = (new User())->forceFill(['id' => $co === 'likha' ? 5 : 6, 'name' => "{$co} user", 'role' => $role]);
        $this->userCompany($u->id, $co);
        $this->actingAs($u);

        return $u;
    }

    private function records(): array
    {
        $req = Request::create('/x', 'GET', ['start_date' => '2026-11-01', 'end_date' => '2026-12-31']);

        return app(PaymentActivityController::class)->records($req)->getData();
    }

    public function test_S_368b_1_payment_records_totals_and_dropdowns_are_the_companys_own(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);

        $this->signIn('incepxion');
        $d = $this->records();
        $this->assertSame(['tI'], collect($d['rows']->items())->pluck('transaction_id')->all());
        $this->assertSame(40.0, $d['totalAmount']);
        $this->assertSame(['222'], $d['adAccountOptions']->pluck('id')->all());
        $this->assertSame(['Visa I'], $d['paymentMethodOptions']->pluck('method')->all());

        $this->signIn('likha');
        $d = $this->records();
        $this->assertSame(['tL'], collect($d['rows']->items())->pluck('transaction_id')->all());
        $this->assertSame(100.0, $d['totalAmount']);
    }

    public function test_S_368b_2_another_companys_payment_row_cannot_be_edited_or_deleted(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);
        $this->signIn('likha');
        $idI = (int) DB::table('payment_activity_ads_manager')->where('transaction_id', 'tI')->value('id');
        $ctl = app(PaymentActivityController::class);

        try {
            $ctl->updateRemarks(Request::create('/x', 'POST', ['id' => $idI, 'field' => 'remarks_1', 'value' => 'hacked']));
            $this->fail('another company\'s row was found');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|NotFoundHttpException) {
        }
        $this->assertSame('not_found', $ctl->destroy(Request::create('/x', 'POST', ['id' => $idI]))->getData(true)['status']);
        $this->assertSame(2, DB::table('payment_activity_ads_manager')->count());
        $this->assertNull(DB::table('payment_activity_ads_manager')->where('id', $idI)->value('remarks_1'));

        $idL = (int) DB::table('payment_activity_ads_manager')->where('transaction_id', 'tL')->value('id');
        $this->assertSame('ok', $ctl->destroy(Request::create('/x', 'POST', ['id' => $idL]))->getData(true)['status']);
    }

    public function test_S_368b_1_offline_ads_screens_show_the_companys_rows_and_an_upload_updates_only_its_own(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);
        $this->signIn('incepxion');

        $this->assertSame(['Camp I'], collect(app(OfflineAdController::class)->index()->getData()['ads']->items())->pluck('campaign_name')->all());
        $this->assertSame(['Camp I'], app(AdsManagerController::class)->index(Request::create('/x'))->getData()['ads']->keys()->all());
        $this->assertSame(['Camp I'], app(AdsManagerController::class)->adsets(Request::create('/x'))->getData()['ads']->keys()->all());

        // The same campaign/ad/day as Likha's row: Incepxion's upload makes its own row, Likha's stays as it was.
        DB::table('offline_ads')->where('campaign_name', 'Camp L')->update(['campaign_id' => 'c1', 'ad_id' => 'a1']);
        $row = ['reporting_starts' => '2026-12-01', 'campaign_id' => 'c1', 'ad_id' => 'a1', 'campaign_name' => 'Camp X', 'adset_name' => 'S',
            'amount_spent' => '9', 'impressions' => '1', 'messages' => '1', 'budget' => '1', 'ad_delivery' => 'active', 'reach' => '1',
            'hook_rate' => null, 'hold_rate' => null];
        app(OfflineAdController::class)->store(Request::create('/x', 'POST', ['jsonData' => json_encode([$row])]));
        $this->assertSame('Camp L', DB::table('offline_ads')->whereNull('host_scope')->where('ad_id', 'a1')->value('campaign_name'));
        $this->assertSame('Camp X', DB::table('offline_ads')->where('host_scope', 'incepxion')->where('ad_id', 'a1')->value('campaign_name'));
    }

    public function test_S_368b_1_ads_managers_and_the_ads_matrix_show_only_the_companys_pages(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);
        $this->signIn('likha');

        $this->assertSame(['Shop L'], collect(app(FromAdsManagerController::class)->view()->getData()['ads']->items())->pluck('page')->all());
        $this->assertSame(['Shop L'], collect(app(AdsViewController::class)->index(Request::create('/x'))->getData()['matrix'])->pluck('page')->all());
        $this->assertSame(1, collect(app(AdsViewController::class)->index(Request::create('/x'))->getData()['matrix'])->first()['orders']);
    }

    public function test_S_368b_2_and_3_the_ads_managers_upload_and_edits_stay_inside_the_company(): void
    {
        $this->companyPages(['Shop L' => 'likha', 'Shop I' => 'incepxion']);
        $this->signIn('likha');
        $ctl = app(FromAdsManagerController::class);

        $ctl->store(Request::create('/x', 'POST', ['jsonData' => json_encode([
            ['page' => 'Shop L', 'reporting_starts' => '2026-12-01', 'amount_spent' => '111'],
            ['page' => 'Shop I', 'reporting_starts' => '2026-12-01', 'amount_spent' => '999'],
            ['page' => 'Shop I', 'reporting_starts' => '2026-12-02', 'amount_spent' => '999'],
        ])]));
        $this->assertSame(['Shop I' => '50', 'Shop L' => '111'], DB::table('ads_managers')->orderBy('page')->pluck('amount_spent', 'page')->all());
        $this->assertSame(2, DB::table('ads_managers')->count());

        $idI = (int) DB::table('ads_managers')->where('page', 'Shop I')->value('id');
        $ctl->updateField(Request::create('/x', 'POST', ['id' => $idI, 'field' => 'amount_spent', 'value' => '1']));
        $ctl->deleteRow(Request::create('/x', 'POST', ['id' => $idI]));
        $this->assertSame('50', DB::table('ads_managers')->where('id', $idI)->value('amount_spent'));
        $idL = (int) DB::table('ads_managers')->where('page', 'Shop L')->value('id');
        $this->assertFalse($ctl->updateField(Request::create('/x', 'POST', ['id' => $idL, 'field' => 'page', 'value' => 'Shop I']))->getData(true)['success']);
    }

    public function test_S_368b_4_one_company_reads_no_company_row_and_lists_every_row(): void
    {
        config(['company.rows' => false]);
        Company::flush();
        $u = (new User())->forceFill(['id' => 5, 'name' => 'ceo', 'role' => 'CEO']);
        $this->actingAs($u);

        $sql = $this->sqlOf(function () use (&$d, &$off, &$view) {
            $d = $this->records();
            $off = app(OfflineAdController::class)->index()->getData()['ads'];
            $view = app(FromAdsManagerController::class)->view()->getData()['ads'];
            app(AdsViewController::class)->index(Request::create('/x'));
            app(AdsManagerController::class)->index(Request::create('/x'));
        });

        $this->assertNoCompanySql($sql);
        $this->assertSame(140.0, $d['totalAmount']);
        $this->assertSame(2, $off->total());
        $this->assertSame(2, $view->total());
    }
}
