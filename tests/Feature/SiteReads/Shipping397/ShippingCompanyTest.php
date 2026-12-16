<?php

namespace Tests\Feature\SiteReads\Shipping397;

use App\Models\AppSetting;
use App\Support\Company;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../../Company/368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/ShippingFixture.php';
require_once __DIR__ . '/SignsPageReads.php';

/**
 * Spec 397 S-397.1: two companies in one database (likha, the server's own, and incepxion). Each key read as one
 * company never returns the other's rows: Shop I, Sender I and its "Secret Item" are incepxion's only. A person of the
 * other company is refused (403 actor) before anything is read.
 */
class ShippingCompanyTest extends JntCompanyTestCase
{
    use ShippingFixture;
    use SignsPageReads;

    private const KEYS = [
        'rts' => ['from' => '2026-10-01', 'to' => '2026-12-10'],
        'hold' => ['from' => '2026-11-01', 'to' => '2026-12-10', 'group' => 'page', 'per_date' => '1'],
        'hold-download' => ['from' => '2026-11-01', 'to' => '2026-12-10'],
        'supply' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeNow();
        $this->seedShipping(true);
    }

    private function personOf(string $co, string $role = 'CEO'): \App\Models\User
    {
        $id = $this->person($role);
        AppSetting::set(Company::USER_PREFIX . $id, $co);
        Company::flush();

        return \App\Models\User::find($id);
    }

    private function readAs(string $co, string $key): string
    {
        $user = $this->personOf($co);
        $class = config('site_page_reads.' . $key);

        return Company::as($co, fn () => json_encode(app($class)->read(self::KEYS[$key] + ['_team_pages' => null], $user), JSON_UNESCAPED_UNICODE));
    }

    public function test_S_397_1_each_key_read_as_likha_never_shows_incepxions_rows(): void
    {
        foreach (array_keys(self::KEYS) as $key) {
            $json = $this->readAs('likha', $key);
            foreach (['Secret Item', 'Shop I"', 'Sender I"', 'Incepxion', 'W90'] as $theirs) {
                $this->assertStringNotContainsString($theirs, $json, "{$key} as likha");
            }
        }
    }

    public function test_S_397_1_each_key_read_as_incepxion_shows_only_its_own_rows(): void
    {
        $rts = json_decode($this->readAs('incepxion', 'rts'), true);
        $this->assertSame(['Sender I'], array_values(array_unique(array_column($rts['rows'], 'sender'))));
        $hold = json_decode($this->readAs('incepxion', 'hold'), true);
        $this->assertSame(['Shop I'], array_values(array_filter(array_column($hold['rows'], 'label'), fn ($l) => $l !== '—')));
        $list = json_decode($this->readAs('incepxion', 'hold-download'), true);
        $this->assertSame(['W902', 'W900'], array_column($list['rows'], 'waybill'));
        $supply = $this->readAs('incepxion', 'supply');
        $this->assertStringContainsString('Secret Item', $supply);
        foreach (['Fan', 'Lotion', 'Lamp'] as $likhas) $this->assertStringNotContainsString('"' . $likhas . '"', $supply);
    }

    public function test_S_397_1_a_person_of_the_other_company_is_refused(): void
    {
        $this->readApiOn();
        $theirs = $this->personOf('incepxion');
        $r = $this->pageRead('page', 'supply', 'site_user=' . $theirs->id);
        // Signed for likha's address: the read runs as likha, where this person is no one.
        $this->assertRefused($r, 403, 'actor');
        // A person of likha reads it.
        $this->pageData($this->pageRead('page', 'supply', 'site_user=' . $this->personOf('likha')->id), 'supply');
    }
}
