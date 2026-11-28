<?php

namespace Tests\Feature\OrderEncode;

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;

/** Spec 322 S-322.6.5: sa compare-final, ang mga bagong code ay sariling grupo, hindi drift. */
class AddressLineCompareTest extends FinalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-23 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_S_322_6_5_the_new_codes_are_their_own_group_in_compare_final(): void
    {
        $line = $this->encoded($this->macro(['STATUS' => null, 'APP SCRIPT CHECKER' => 'TO FIX']), ['final' => 'Address Line', 'proceed' => false, 'line_missing' => true]);
        $place = $this->encoded($this->macro(['STATUS' => null, 'APP SCRIPT CHECKER' => 'Barangay']), ['final' => 'Barangay and Address Line', 'proceed' => false, 'line_missing' => true]);
        $drift = $this->encoded($this->macro(['STATUS' => null, 'APP SCRIPT CHECKER' => 'Barangay']), ['final' => '✅', 'proceed' => true]);
        $same = $this->encoded($this->macro());

        Artisan::call('order-encode:compare-final');

        $this->assertSame('address_line', $line->fresh()->final_compare['fields']['checker']);
        $this->assertSame('address_line', $place->fresh()->final_compare['fields']['checker']);
        $this->assertSame('different', $drift->fresh()->final_compare['fields']['checker'], 'an old-code difference is still drift');
        $this->assertSame('same', $same->fresh()->final_compare['fields']['checker']);

        $page = $this->actingAs($this->user('CEO', 'ceo@example.test'))->get('/order-encode/final?from=2026-10-23&to=2026-10-23')->assertOk();
        $page->assertSee('Address Line codes');
        $this->assertSame(2, $page->viewData('tiles')['address_line_codes']);
    }
}
