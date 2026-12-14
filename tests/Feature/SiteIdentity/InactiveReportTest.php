<?php

namespace Tests\Feature\SiteIdentity;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 379: site-identity:inactive-report, run before turn-on, because turning the API on refuses deactivated people at /login. Per company, the deactivated people who signed
 * in during the last 30 days: counts and ids, no names, no emails.
 */
class InactiveReportTest extends SiteIdentityTestCase
{
    public function test_the_report_counts_recent_deactivated_sign_ins_per_company_with_ids_only(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->timestamp('last_login_at')->nullable());
        $a = $this->person('likha', 'Marketing', 'secret-a@example.test', 'Inactive', 'Hidden Name A');
        $b = $this->person('likha', 'Marketing', 'secret-b@example.test', 'inactive ', 'Hidden Name B');
        $old = $this->person('likha', 'Marketing', 'old@example.test', 'Inactive');
        $active = $this->person('incepxion', 'Marketing', 'act@example.test');
        DB::table('users')->whereIn('id', [$a->id, $b->id, $active->id])->update(['last_login_at' => now()->subDays(3)]);
        DB::table('users')->where('id', $old->id)->update(['last_login_at' => now()->subDays(31)]);

        $this->assertSame(0, Artisan::call('site-identity:inactive-report'));
        $out = Artisan::output();
        $this->assertStringContainsString("likha: 2 (user ids: {$a->id}, {$b->id})", $out);
        $this->assertStringContainsString('incepxion: 0', $out);
        foreach (['Hidden Name', 'secret-a@', 'secret-b@', 'old@', (string) $old->id . ','] as $never) $this->assertStringNotContainsString($never, $out);
    }
}
