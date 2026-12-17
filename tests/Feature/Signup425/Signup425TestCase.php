<?php

namespace Tests\Feature\Signup425;

use App\Models\User;
use App\Services\CompanySignup\CompanySignup;
use App\Support\Company;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Signup414\Signup414TestCase;

require_once __DIR__ . '/../Signup414/Signup414TestCase.php';

/**
 * Spec 425 tests: the 414 setup (Incepxion the server's company, Likha the second with its own bot secret, both active,
 * the identity API on, a platform admin of Incepxion). A new company is made the bot's way: `POST signup/company` as
 * actor 0, then the platform admin approves it. Its people's calls are signed with Incepxion's secret (the server's own
 * company), as the bot signs them; SiteIdentityTestCase::api() does that by default for any company but Likha.
 */
abstract class Signup425TestCase extends Signup414TestCase
{
    protected const NEW_GMAIL = 'glow.owner@gmail.com';
    protected const NEW_SUB = '114000000000000000425';

    private ?User $admin = null;

    /** The bot's sign-up request for $gmail; returns the request id. */
    protected function botRequest(string $gmail = self::NEW_GMAIL, string $sub = self::NEW_SUB, string $name = 'Glow Salon'): int
    {
        $r = $this->api('POST', 'signup/company', ['google_subject' => $sub, 'gmail' => $gmail, 'name' => $name,
            'business_type' => 'appointments', 'industry' => 'salon_spa'], 0);
        $r->assertStatus(201);

        return (int) $r->json('request.id');
    }

    /**
     * A company made by an approved sign-up: [slug, its Owner]. The platform admin approves through the identity API, as
     * the bot's platform screen does.
     *
     * @return array{0: string, 1: User}
     */
    protected function newCompany(string $gmail = self::NEW_GMAIL, string $sub = self::NEW_SUB, string $name = 'Glow Salon'): array
    {
        $id = $this->botRequest($gmail, $sub, $name);
        $admin = $this->admin ??= $this->platformAdmin();
        $r = $this->api('POST', "platform/companies/{$id}/approve", null, $admin);
        $r->assertOk();
        Company::flush();
        $slug = (string) $r->json('company.slug');
        $owner = User::find((int) $r->json('company.owner_user_id'));
        $this->assertNotNull($owner);
        $this->assertSame($slug, Company::ofUser($owner));

        return [$slug, $owner];
    }

    /** sign-in-google as the bot sends it (actor 0, Incepxion's secret). */
    protected function googleApi(string $sub): TestResponse
    {
        return $this->api('POST', 'sign-in-google', ['google_subject' => $sub, 'client_ip' => '203.0.113.7'], 0);
    }

    protected function cancelApi(string $gmail, string $sub, User|int $actor = 0, array $o = []): TestResponse
    {
        return $this->api('POST', 'signup/cancel', ['gmail' => $gmail, 'google_subject' => $sub], $actor, $o);
    }

    protected function approveDirect(int $id): void
    {
        CompanySignup::approve($id, (int) $this->platformAdmin('incepxion', uniqid('pa') . '@example.test')->id);
        Company::flush();
    }
}
