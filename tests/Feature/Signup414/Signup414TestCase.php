<?php

namespace Tests\Feature\Signup414;

use App\Models\User;
use App\Services\CompanySignup\CompanySignup;
use App\Support\Company;
use App\Support\PlatformAdmins;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Google391\Google391TestCase;

require_once __DIR__ . '/../Google391/Google391TestCase.php';

/**
 * Spec 414 tests: the 391 setup (Incepxion the server's company at https://incepxion.pro, Likha the second company,
 * active; Google faked at its two endpoints; the identity API on) plus the 414 migration. A platform admin is an
 * Incepxion Owner made here.
 */
abstract class Signup414TestCase extends Google391TestCase
{
    protected const GMAIL = 'new.owner@gmail.com';
    protected const SUB = '114000000000000000414';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_12_17_414000_seed_platform_admins.php'], '--force' => true]);
        Storage::fake('local');
    }

    /** An active Owner of the server's company, listed as the platform admin. */
    protected function platformAdmin(string $co = 'incepxion', string $email = 'platform@example.test'): User
    {
        $u = $this->person($co, 'Owner', $email);
        $ids = PlatformAdmins::ids();
        $ids[] = (int) $u->id;
        DB::table('app_settings')->updateOrInsert(['key' => PlatformAdmins::KEY], ['value' => json_encode(array_values(array_unique($ids)))]);

        return $u;
    }

    /** The Google round trip of an unknown Gmail on $host: lands on the form (or the status page). */
    protected function arrive(string $gmail = self::GMAIL, string $sub = self::SUB, string $host = self::INCEPXION): TestResponse
    {
        return $this->googleSignIn($host, $sub, $gmail);
    }

    /** Arrive, then send the form; returns the store answer. */
    protected function request(array $fields = [], string $gmail = self::GMAIL, string $sub = self::SUB, string $host = self::INCEPXION): TestResponse
    {
        $this->arrive($gmail, $sub, $host);

        return $this->post($host . '/signup/company', $fields + ['name' => 'Bright Smile Dental', 'business_type' => 'appointments',
            'industry' => 'dental_clinic', 'profile' => 'A family dental clinic.']);
    }

    /** The newest request row of $gmail (decoded). */
    protected function stored(string $gmail = self::GMAIL): ?array
    {
        return \App\Services\CompanySignup\SignupRequests::latestFor($gmail);
    }

    protected function png(int $w = 64, int $h = 64, string $name = 'logo.png'): UploadedFile
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 10, 120, 200));
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    protected function signupSession(): ?array
    {
        return session(CompanySignup::SESSION);
    }

    /** Approve the newest request of $gmail as $admin through the screen. */
    protected function approve(User $admin, string $gmail = self::GMAIL): TestResponse
    {
        $id = $this->stored($gmail)['id'];
        $this->signOut();
        $this->actingAs($admin);
        $r = $this->post(self::INCEPXION . "/platform/companies/{$id}/approve");
        $this->signOut();
        Company::flush();

        return $r;
    }
}
