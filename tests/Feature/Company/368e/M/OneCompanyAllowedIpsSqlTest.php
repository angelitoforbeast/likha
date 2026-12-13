<?php

namespace Tests\Feature\Company\S368e\M;

require_once dirname(__DIR__) . '/E2/SliceE2TestCase.php';

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\AllowedIp;
use App\Models\PageSetting;
use App\Support\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Company\S368e\E2\SliceE2TestCase;

/**
 * Spec 368e amendment 1: with one company on the server the allowed-IP list page, its saves and the login gate send the
 * SQL they sent before the amendment (fixture recorded on 291046c8's code), with the company rows switch off and on, and
 * let the same people in.
 */
class OneCompanyAllowedIpsSqlTest extends SliceE2TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/one-company-allowed-ips-sql.json';

    public function test_368e_a1_one_company_the_allowed_ips_sql_and_gate_equal_the_base(): void
    {
        $out = [];
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            if ($rows) PageSetting::create(['page_name' => 'Shop L', 'provider' => Company::PROVIDER, 'key' => Company::KEY, 'value' => 'likha', 'active' => true]);
            Company::flush();
            $out[$rows ? 'rows' : 'no_rows'] = $this->measured($rows ? '1' : '2');
        }

        if (getenv('S368E_A1_RECORD_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE));
            file_put_contents(self::FIXTURE, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->markTestSkipped('fixture recorded');
        }
        $this->assertSame(json_decode((string) file_get_contents(self::FIXTURE), true), $out);
    }

    public function test_368e_a1_one_company_the_page_has_no_company_picker(): void
    {
        foreach ([false, true] as $rows) {
            config(['company.default' => 'likha', 'company.rows' => $rows]);
            Company::flush();
            $this->signIn('likha');
            $this->get('/allowed-ips')->assertOk()->assertDontSee('name="company"', false);
        }
    }

    /** @return array<string, mixed> step => SQL (and the gate's answers) */
    private function measured(string $n): array
    {
        $staff = $this->person('likha', 'Marketing');
        $oic = $this->signIn('likha', 'Data Encoder - OIC');
        $this->get('/owner/users'); // warm what a running server has cached
        $out = [];
        $steps = [
            'oic_store' => fn () => $this->post('/allowed-ips', ['ip_address' => "198.51.100.4{$n}", 'label' => 'Office'])->assertRedirect(),
            'oic_index' => fn () => $this->get('/allowed-ips')->assertOk(),
        ];
        foreach ($steps as $name => $fn) $out[$name] = $this->sql($fn);

        $ceo = $this->signIn('likha');
        $id = (int) AllowedIp::where('ip_address', "198.51.100.4{$n}")->value('id');
        $steps = [
            'ceo_index' => fn () => $this->get('/allowed-ips')->assertOk(),
            'ceo_update' => fn () => $this->put('/allowed-ips/' . $id, ['ip_address' => "198.51.100.5{$n}", 'label' => 'Office 2'])->assertRedirect(),
            'gate_in' => fn () => $this->gate($staff, "198.51.100.5{$n}"),
            'gate_out' => fn () => $this->gate($staff, '192.0.2.9'),
            'gate_oic' => fn () => $this->gate($oic, "198.51.100.5{$n}"),
            'ceo_delete' => function () use ($id, $ceo) { $this->actingAs($ceo); $this->delete('/allowed-ips/' . $id)->assertRedirect(); },
        ];
        foreach ($steps as $name => $fn) {
            $answer = null;
            $out[$name] = $this->sql(function () use ($fn, &$answer) { $answer = $fn(); });
            if (is_int($answer)) $out[$name . '_answer'] = $answer;
        }

        return $out;
    }

    private function sql(callable $fn): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $fn();
        $q = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $q;
    }

    private function gate($user, string $ip): int
    {
        Auth::login($user);
        $request = Request::create('/dashboard', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
        try {
            // new, not app(): the test base binds a pass-through in its place (withoutMiddleware).
            (new AllowedIpMiddleware())->handle($request, fn () => response('ok'));

            return 200;
        } catch (HttpException $e) {
            return $e->getStatusCode();
        }
    }
}
