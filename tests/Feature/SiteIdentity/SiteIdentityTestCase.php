<?php

namespace Tests\Feature\SiteIdentity;

use App\Models\User;
use App\Support\Company;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Company\S378\SecondCompany;
use Tests\TestCase;

require_once __DIR__ . '/../Company/378/SecondCompany.php';

/**
 * Base of the spec 379 identity API tests (sqlite in memory, no network). Production's shape: one app for two companies
 * (APP_COMPANY_ROWS on), Incepxion the server's company and Likha the second, both active, each with its own
 * incepxionbot site secret (test-only values). The API is on (`site_identity.enabled` = 1) unless a test turns it off.
 *
 * Requests are signed by this class's own signer, written apart from App\Services\SiteIdentity\IdentitySigning so a
 * bug there can't hide in both, and sent through the HTTP kernel with the raw URI and body kept exactly as given.
 */
abstract class SiteIdentityTestCase extends TestCase
{
    use SecondCompany;

    protected const PASSWORD = 'right-pass-379';
    /** Test-only secrets, never used in an environment. */
    protected const INCEPXION_SECRET = 'incepxion-ixb-secret-379-test';
    protected const NOW = '2026-12-15 10:00:00';
    protected const PREFIX = '/api/gateway/site/identity/';
    protected const BOT_ADDR = '10.20.30.40';

    private int $nonceSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(\Carbon\Carbon::parse(self::NOW, 'Asia/Manila'));

        Schema::create('employee_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('employee_code')->nullable();
            $t->string('role')->nullable();
            $t->string('employment_type')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('supervisor_id')->nullable();
            $t->timestamps();
        });
        foreach (['tasks', 'everyday_tasks'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('user_id');
                $t->string('task_name')->nullable();
                $t->date('due_date')->nullable();
                $t->string('status')->nullable();
                $t->timestamps();
            });
        }
        $paths = [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2025_06_30_135433_create_allowed_ips_table.php',
            'database/migrations/2025_07_06_021724_create_permission_tables.php',
            'database/migrations/2026_02_26_000001_add_created_by_to_allowed_ips_table.php',
            'database/migrations/2026_04_10_000003_create_app_settings_table.php',
            'database/migrations/2026_12_17_419300_create_org_change_logs_table.php',
            'database/migrations/2026_05_20_160000_add_password_plain_to_users.php',
            'database/migrations/2026_11_29_298000_add_created_by_to_users.php',
            'database/migrations/2026_12_11_369000_encrypt_password_plain_on_users.php',
            'database/migrations/2026_12_12_368620_add_host_scope_to_allowed_ips.php',
            'database/migrations/2026_12_12_368630_allowed_ips_unique_per_company.php',
            'database/migrations/2026_12_15_379100_site_identity_google_subject_and_admin_role.php',
        ];
        foreach (glob(base_path('database/migrations/*nav*')) as $file) $paths[] = 'database/migrations/' . basename($file);
        sort($paths);
        Artisan::call('migrate', ['--path' => $paths, '--force' => true]);

        // Incepxion (the server's company) signs with its env secret; likhaOnIncepxion adds Likha's own rows.
        config([
            'services.incepxionbot.url' => 'https://incepxionbot.test', 'services.incepxionbot.site_key' => 'ibs_incepxion',
            'services.incepxionbot.site_secret' => self::INCEPXION_SECRET,
            'services.forbeast_site.key' => '', 'services.forbeast_site.secret' => '', 'services.gateway.url' => '',
        ]);
        $this->likhaOnIncepxion();
        $this->identityOn(true);
    }

    protected function identityOn(bool $on): void
    {
        DB::table('app_settings')->where('key', 'site_identity.enabled')->delete();
        if ($on) DB::table('app_settings')->insert(['key' => 'site_identity.enabled', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A person of $co: user, profile (role, status) and company row. */
    protected function person(string $co, ?string $role, ?string $email = null, string $status = 'Active', ?string $name = null): User
    {
        $user = User::create(['name' => $name ?? ($role ?? 'Person') . ' of ' . $co, 'email' => $email ?? uniqid('p') . '@example.test', 'password' => self::PASSWORD]);
        DB::table('employee_profiles')->where('user_id', $user->id)->update(['role' => $role, 'status' => $status, 'name' => $name ?? $user->name]);
        DB::table('app_settings')->insert(['key' => Company::USER_PREFIX . $user->id, 'value' => $co, 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();

        return $user->fresh();
    }

    protected function allowIp(string $co, string $ip): void
    {
        DB::table('allowed_ips')->insert(['ip_address' => $ip, 'label' => 'test', 'host_scope' => $co === Company::default() ? null : $co,
            'created_at' => now(), 'updated_at' => now()]);
    }

    protected function secretOf(string $co): string
    {
        return $co === 'likha' ? self::$likhaIxbSecret : self::INCEPXION_SECRET;
    }

    // ---- Signing, written independently of the app's signer ----

    public static function signature(string $secret, string $method, string $path, string $canonicalQuery, string $ts, string $nonce, string $actor, string $body): string
    {
        $k = hash_hmac('sha256', 'forbeast-site-identity-v1', $secret, true);

        return hash_hmac('sha256', "v1\n" . strtoupper($method) . "\n" . $path . "\n" . $canonicalQuery . "\n" . $ts . "\n" . $nonce . "\n" . $actor . "\n" . hash('sha256', $body), $k);
    }

    protected function nonce(): string
    {
        return md5('identity-nonce-' . (++$this->nonceSeq) . '-' . $this->name());
    }

    /**
     * A signed call. $path is under the identity prefix ('sign-in', 'users?page=2'); $body an array (JSON) or the raw
     * string. $actor a User, an id or 0. Options: co (whose secret; default the actor's company, Incepxion for 0), secret,
     * ts, nonce, signature, sign_path, sign_method, sign_body, headers, server, keep (the raw content sent), host.
     */
    protected function api(string $method, string $path, array|string|null $body, User|int $actor, array $o = []): TestResponse
    {
        $actorId = $actor instanceof User ? (int) $actor->id : $actor;
        $content = is_array($body) ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $body;
        [$p, $q] = array_pad(explode('?', self::PREFIX . $path, 2), 2, '');
        $co = $o['co'] ?? ($actorId === 0 ? 'incepxion' : Company::ofUser($actorId));
        $ts = (string) ($o['ts'] ?? now()->getTimestamp());
        $nonce = $o['nonce'] ?? $this->nonce();
        $sig = $o['signature'] ?? 'v1=' . self::signature($o['secret'] ?? $this->secretOf($co), $o['sign_method'] ?? $method, $o['sign_path'] ?? $p, $q,
            $ts, $nonce, (string) ($o['sign_actor'] ?? $actorId), $o['sign_body'] ?? $content);
        $headers = ['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $nonce,
            'X-Site-Read-Actor' => (string) $actorId, 'X-Site-Read-Signature' => $sig, 'Content-Type' => 'application/json'];
        foreach ($o['drop'] ?? [] as $name) unset($headers[$name]);

        return $this->send($method, self::PREFIX . $path, ($o['headers'] ?? []) + $headers, $content, $o['server'] ?? []);
    }

    protected function send(string $method, string $uri, array $headers, string $content, array $server = []): TestResponse
    {
        $request = Request::create('https://incepxion.pro' . $uri, $method, [], [], [], $server + ['REMOTE_ADDR' => self::BOT_ADDR], $content);
        foreach ($headers as $name => $value) $request->headers->set($name, $value);
        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        \Illuminate\Support\Facades\Auth::forgetGuards();

        return TestResponse::fromBaseResponse($response, $request);
    }

    protected function signIn(string $email, string $password = self::PASSWORD, string $ip = '203.0.113.7', array $o = []): TestResponse
    {
        return $this->api('POST', 'sign-in', ['email' => $email, 'password' => $password, 'client_ip' => $ip], 0, $o);
    }

    protected function assertError(TestResponse $r, int $status, string $code): array
    {
        $r->assertStatus($status);
        $j = json_decode($r->getContent(), true);
        $this->assertIsArray($j, $r->getContent());
        $this->assertSame($code, $j['error'] ?? null, $r->getContent());
        $this->assertIsString($j['message'] ?? null);
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));

        return $j;
    }

    /** The user shape: exactly the eight fields. */
    protected function assertUserShape(array $u): void
    {
        $this->assertSame(['id', 'name', 'email', 'company', 'role', 'active', 'google_linked', 'updated_at'], array_keys($u));
    }
}
