<?php

namespace Tests\Feature\SiteIdentity;

use App\Services\SiteIdentity\IdentitySigning;
use App\Services\SiteIdentity\UserShape;
use App\Services\SiteRead\SiteReadSigning;
use App\Support\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Spec 379, the API contract shared with Forbeast spec 090: every route, its auth, its 200 shape and its error codes;
 * the signature fixture both sides pin; read and identity signatures never cross; the off switch; the serializers.
 */
class IdentityContractTest extends SiteIdentityTestCase
{
    /**
     * The fixture shared with spec 090 (computed before the build with Herd PHP 8.4, apart from both signers): a fixed
     * secret, method, path, query, body, timestamp, nonce and actor, and the signature each side must produce.
     */
    public const FIXTURES = [
        'sign-in' => [
            'secret' => 'test-root-secret-379',
            'method' => 'POST',
            'path' => '/api/gateway/site/identity/sign-in',
            'query' => '',
            'body' => '{"email":"ana@example.test","password":"pw-379","client_ip":"203.0.113.7"}',
            'ts' => '1765800000',
            'nonce' => '0123456789abcdef0123456789abcdef',
            'actor' => '0',
            'body_sha256' => 'db1812593ce4707f20e2228a550d7c03e670da2c94e0030432b47076653e7eb6',
            'signature' => '1394f1cfaa3b8cd3dc5d14c26750e8200641c793929997b84333d39349786e92',
            // The same text signed with the read API's key (forbeast-site-read-v1): what a read signature would be.
            'read_signature' => 'b4cfba36f297ab35bbb117ed5003aeee6eaf5f5d81db9c2671f2423c3d9e1225',
        ],
        'users page 2' => [
            'secret' => 'test-root-secret-379',
            'method' => 'GET',
            'path' => '/api/gateway/site/identity/users',
            'query' => 'page=2',
            'body' => '',
            'ts' => '1765800000',
            'nonce' => '0123456789abcdef0123456789abcdef',
            'actor' => '12',
            'body_sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            'signature' => '0c6f61bdae56e35e476ff2bb7c46b7807d9b0aee4b33457b2fcdf8a8fdd77a32',
            'read_signature' => null,
        ],
    ];

    /** Every identity route: method, path (under the prefix), name. */
    public const ROUTES = [
        ['POST', 'sign-in', 'site-identity.sign-in'],
        ['POST', 'sign-in-google', 'site-identity.sign-in-google'],
        ['GET', 'roles', 'site-identity.roles'],
        // Spec 419 amendment 3: the Assign roles screen.
        ['GET', 'roles/assignable', 'site-identity.roles.assignable'],
        ['GET', 'users', 'site-identity.users'],
        ['POST', 'users', 'site-identity.users.create'],
        ['POST', 'users/roles', 'site-identity.users.roles'],
        ['GET', 'users/{id}', 'site-identity.users.show'],
        ['PATCH', 'users/{id}', 'site-identity.users.update'],
        ['POST', 'users/{id}/password', 'site-identity.users.password'],
        ['POST', 'users/{id}/deactivate', 'site-identity.users.deactivate'],
        ['POST', 'users/{id}/reactivate', 'site-identity.users.reactivate'],
        ['POST', 'users/{id}/google', 'site-identity.users.google'],
        ['DELETE', 'users/{id}/google', 'site-identity.users.google.destroy'],
        ['GET', 'chart', 'site-identity.chart'],
        ['PUT', 'chart', 'site-identity.chart.import'],
        ['POST', 'chart/boxes', 'site-identity.chart.boxes'],
        ['PATCH', 'chart/boxes/{box}', 'site-identity.chart.boxes.update'],
        ['DELETE', 'chart/boxes/{box}', 'site-identity.chart.boxes.destroy'],
        ['POST', 'chart/moves', 'site-identity.chart.moves'],
        // Spec 411: the team picker's pages, the levels and the role map.
        ['GET', 'chart/pages', 'site-identity.chart.pages'],
        ['GET', 'chart/history', 'site-identity.chart.history'],
        ['PUT', 'chart/levels', 'site-identity.chart.levels'],
        ['PUT', 'chart/roles', 'site-identity.chart.roles'],
        // Spec 413b: the company's page access switch, for the bot's Levels and roles panel.
        ['PUT', 'chart/page-access', 'site-identity.chart.page-access'],
        ['POST', 'chart/team-pages/claim', 'site-identity.chart.team-pages.claim'],
        // Spec 419b: where boxes were dragged, and "Tidy up".
        ['PUT', 'chart/layout', 'site-identity.chart.layout'],
        // Spec 392 (also behind bot_sign_on.enabled).
        ['GET', 'menu', 'site-identity.menu'],
        ['POST', 'sign-on', 'site-identity.sign-on'],
        ['POST', 'sign-on/match', 'site-identity.sign-on.match'],
        // Spec 412: the bookings (the bot's booking screens).
        ['GET', 'bookings/calendar', 'site-identity.bookings.calendar'],
        ['GET', 'bookings/day', 'site-identity.bookings.day'],
        ['GET', 'bookings/open-times', 'site-identity.bookings.open-times'],
        ['GET', 'bookings/setup', 'site-identity.bookings.setup'],
        ['PUT', 'bookings/setup/services', 'site-identity.bookings.services'],
        ['PUT', 'bookings/setup/staff', 'site-identity.bookings.staff'],
        ['PUT', 'bookings/setup/staff/{id}/hours', 'site-identity.bookings.hours'],
        ['PUT', 'bookings/setup/settings', 'site-identity.bookings.settings'],
        ['POST', 'bookings', 'site-identity.bookings.create'],
        ['PATCH', 'bookings/{id}', 'site-identity.bookings.patch'],
        // Spec 448: the desk's views, Block time, Raw data / Calendar fields / Preview JSON.
        ['GET', 'bookings/schedule', 'site-identity.bookings.schedule'],
        ['GET', 'bookings/list', 'site-identity.bookings.list'],
        ['GET', 'bookings/attention', 'site-identity.bookings.attention'],
        ['GET', 'bookings/slots', 'site-identity.bookings.slots'],
        ['POST', 'bookings/blocks', 'site-identity.bookings.block'],
        ['GET', 'bookings/raw', 'site-identity.bookings.raw'],
        ['POST', 'bookings/raw/fields', 'site-identity.bookings.raw-fields'],
        ['POST', 'bookings/raw/preview', 'site-identity.bookings.raw-preview'],
        // Spec 414: company sign-up and the platform admins' approval.
        ['POST', 'signup/company', 'site-identity.signup.company'],
        ['GET', 'signup/status', 'site-identity.signup.status'],
        // Spec 425: the bot's Cancel request.
        ['POST', 'signup/cancel', 'site-identity.signup.cancel'],
        ['GET', 'platform/companies', 'site-identity.platform.companies'],
        ['POST', 'platform/companies/{id}/approve', 'site-identity.platform.companies.approve'],
        ['POST', 'platform/companies/{id}/reject', 'site-identity.platform.companies.reject'],
        // Spec 436: the platform admins change a company's business type.
        ['POST', 'platform/companies/{company}/business-type', 'site-identity.platform.companies.business-type'],
        // Spec 421: the bot's Page settings screens (list, editor, Generate) through one route, the action in the path.
        ['GET', 'page-settings/{action}', 'site-identity.page-settings'],
        // Spec 462: the Company settings screen and its profile save.
        ['GET', 'company-settings', 'site-identity.company-settings'],
        ['POST', 'company-settings/profile', 'site-identity.company-settings.profile'],
        // Amendment 462-2: the company logo and its removal.
        ['POST', 'company-settings/logo', 'site-identity.company-settings.logo'],
        ['DELETE', 'company-settings/logo', 'site-identity.company-settings.logo.destroy'],
    ];

    /** The chart edit bodies agreed with the bot (every write carries `version`, an add carries `add_key`). */
    public const CHART_BODIES = [
        'add' => ['POST', 'chart/boxes', ['title' => 'Head of Sales', 'parent_id' => null, 'add_key' => '0123456789abcdef0123456789abcdef', 'version' => 0]],
        'rename' => ['PATCH', 'chart/boxes/{box}', ['title' => 'Sales Head', 'version' => 1]],
        'move under' => ['PATCH', 'chart/boxes/{box}', ['parent_id' => null, 'version' => 1]],
        'fill' => ['PATCH', 'chart/boxes/{box}', ['user_id' => '{user}', 'version' => 1]],
        'empty' => ['PATCH', 'chart/boxes/{box}', ['user_id' => null, 'version' => 2]],
        'move person' => ['POST', 'chart/moves', ['user_id' => '{user}', 'box_id' => '{box2}', 'version' => 1]],
        'remove' => ['DELETE', 'chart/boxes/{box}', ['version' => 1]],
        'import' => ['PUT', 'chart', ['mode' => 'import', 'version' => 0, 'chart' => ['v' => 1, 'boxes' => [['id' => 'aaaaaaaaaaaa', 'title' => 'CEO', 'parent_id' => null, 'user_id' => null]]]]],
    ];

    public function test_the_fixture_signatures_are_the_agreed_values(): void
    {
        foreach (self::FIXTURES as $name => $f) {
            $this->assertSame($f['body_sha256'], hash('sha256', $f['body']), $name);
            $text = IdentitySigning::text($f['method'], $f['path'], $f['query'], $f['ts'], $f['nonce'], $f['actor'], $f['body']);
            $this->assertSame("v1\n{$f['method']}\n{$f['path']}\n{$f['query']}\n{$f['ts']}\n{$f['nonce']}\n{$f['actor']}\n{$f['body_sha256']}", $text, $name);
            $this->assertSame($f['signature'], IdentitySigning::sign(IdentitySigning::key($f['secret']), $text), $name);
            $this->assertSame($f['signature'], self::signature($f['secret'], $f['method'], $f['path'], $f['query'], $f['ts'], $f['nonce'], $f['actor'], $f['body']), $name);
            if ($f['read_signature'] !== null) {
                $this->assertSame($f['read_signature'], SiteReadSigning::sign(SiteReadSigning::key($f['secret']), $text), $name);
                $this->assertNotSame($f['signature'], $f['read_signature']);
            }
        }
    }

    public function test_the_fixture_request_passes_the_guard(): void
    {
        $f = self::FIXTURES['sign-in'];
        config(['services.incepxionbot.site_secret' => $f['secret']]);
        $this->travelTo(\Carbon\Carbon::createFromTimestamp((int) $f['ts']));
        $r = $this->send('POST', $f['path'], ['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $f['ts'], 'X-Site-Read-Nonce' => $f['nonce'],
            'X-Site-Read-Actor' => '0', 'X-Site-Read-Signature' => 'v1=' . $f['signature'], 'Content-Type' => 'application/json'], $f['body']);
        // Past the signature: no such account.
        $this->assertError($r, 401, 'invalid_credentials');
        $r = $this->send('POST', $f['path'], ['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $f['ts'], 'X-Site-Read-Nonce' => str_repeat('1', 32),
            'X-Site-Read-Actor' => '0', 'X-Site-Read-Signature' => 'v1=' . $f['read_signature'], 'Content-Type' => 'application/json'], $f['body']);
        $this->assertError($r, 401, 'unauthorized');
    }

    public function test_a_read_api_signature_fails_on_identity_routes_and_the_other_way_round(): void
    {
        $this->person('likha', 'CEO', 'boss@example.test');
        $body = json_encode(['email' => 'boss@example.test', 'password' => self::PASSWORD, 'client_ip' => '203.0.113.7']);
        $ts = (string) now()->getTimestamp();
        $read = fn (string $text) => hash_hmac('sha256', $text, hash_hmac('sha256', 'forbeast-site-read-v1', self::INCEPXION_SECRET, true));
        $text = "v1\nPOST\n/api/gateway/site/identity/sign-in\n\n{$ts}\n" . str_repeat('c', 32) . "\n0\n" . hash('sha256', $body);
        $r = $this->api('POST', 'sign-in', $body, 0, ['nonce' => str_repeat('c', 32), 'signature' => 'v1=' . $read($text)]);
        $this->assertError($r, 401, 'unauthorized');

        // An identity signature on a read: refused at the signature (401 refused); the read signature passes it (here
        // to the next check, the actors row, which is off).
        $path = '/api/gateway/site/reads/nav';
        $nonce = str_repeat('d', 32);
        $readText = "v1\nGET\n{$path}\n\n{$ts}\n{$nonce}\n42\n" . hash('sha256', '');
        $headers = fn (string $sig, string $n) => ['X-Site-Read-Version' => '1', 'X-Site-Read-Timestamp' => $ts, 'X-Site-Read-Nonce' => $n,
            'X-Site-Read-Actor' => '42', 'X-Site-Read-Signature' => 'v1=' . $sig];
        $identitySig = hash_hmac('sha256', $readText, hash_hmac('sha256', 'forbeast-site-identity-v1', self::INCEPXION_SECRET, true));
        $refused = $this->send('GET', $path, $headers($identitySig, $nonce), '');
        $refused->assertStatus(401);
        $this->assertSame('refused', $refused->json('error'));
        $passed = $this->send('GET', $path, $headers($read($readText), $nonce), '');
        $this->assertNotSame(401, $passed->status());
    }

    public function test_every_route_is_registered_with_the_guard(): void
    {
        foreach (self::ROUTES as [$method, $path, $name]) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertSame('api/gateway/site/identity/' . $path, $route->uri(), $name);
            $this->assertContains($method, $route->methods(), $name);
            $this->assertContains(\App\Http\Middleware\SiteIdentityGuard::class, $route->gatherMiddleware(), $name);
        }
        $all = array_filter(iterator_to_array(Route::getRoutes()), fn ($r) => str_starts_with($r->uri(), 'api/gateway/site/identity'));
        $this->assertCount(count(self::ROUTES), $all, 'no route beyond the contract');
    }

    public function test_every_route_answers_404_when_the_switch_is_off_and_401_unsigned_when_on(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->identityOn(false);
        foreach (self::ROUTES as [$method, $path]) {
            $p = str_replace(['{id}', '{box}', '{action}', '{company}'], [(string) $ceo->id, 'aaaaaaaaaaaa', 'list', 'likha'], $path);
            $this->assertError($this->api($method, $p, $method === 'GET' ? null : [], $ceo), 404, 'not_found');
        }
        DB::table('app_settings')->insert(['key' => 'site_identity.enabled', 'value' => '0', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertError($this->api('GET', 'roles', null, $ceo), 404, 'not_found');
        $this->identityOn(true);
        foreach (self::ROUTES as [$method, $path]) {
            $p = str_replace(['{id}', '{box}', '{action}', '{company}'], [(string) $ceo->id, 'aaaaaaaaaaaa', 'list', 'likha'], $path);
            $this->assertError($this->send($method, self::PREFIX . $p, ['Content-Type' => 'application/json'], ''), 401, 'unauthorized');
        }
    }

    public function test_the_200_shapes(): void
    {
        $ceo = $this->person('likha', 'CEO', 'boss@example.test');
        $m = $this->person('likha', 'Marketing Staff 1');
        $this->assertSame(['roles', 'creatable_by_actor'], array_keys($this->api('GET', 'roles', null, $ceo)->assertOk()->json()));
        $this->assertSame(['user'], array_keys($this->signIn('boss@example.test')->assertOk()->json()));
        $this->assertSame(['users', 'next_page'], array_keys($this->api('GET', 'users', null, $ceo)->assertOk()->json()));
        $this->assertUserShape($this->api('GET', "users/{$m->id}", null, $ceo)->assertOk()->json('user'));
        $this->assertUserShape($this->api('POST', 'users', ['name' => 'N', 'email' => 'n@example.test', 'role' => 'Marketing Staff 1', 'password' => 'pass-379', 'idempotency_key' => 'contract-0001'], $ceo)->assertOk()->json('user'));
        $this->assertUserShape($this->api('PATCH', "users/{$m->id}", ['name' => 'M2'], $ceo)->assertOk()->json('user'));
        $this->assertSame(['ok' => true], $this->api('POST', "users/{$m->id}/password", ['password' => 'pass-379'], $ceo)->assertOk()->json());
        $this->assertUserShape($this->api('POST', "users/{$m->id}/deactivate", null, $ceo)->assertOk()->json('user'));
        $this->assertUserShape($this->api('POST', "users/{$m->id}/reactivate", null, $ceo)->assertOk()->json('user'));
        $this->assertUserShape($this->api('POST', "users/{$ceo->id}/google", ['google_subject' => 'g-1', 'google_email' => 'b@gmail.com'], $ceo)->assertOk()->json('user'));
        $this->assertUserShape($this->api('DELETE', "users/{$ceo->id}/google", null, $ceo)->assertOk()->json('user'));
        $chart = $this->api('GET', 'chart', null, $ceo)->assertOk()->json();
        $this->assertSame(['chart' => ['v' => 1, 'version' => 0, 'boxes' => []]], $chart);
    }

    public function test_the_roles_answer(): void
    {
        // Spec 385: Owner first in the list; a CEO is not offered it (only an Owner is: OwnerSiteApiTest).
        $expect = ['Owner', 'CEO', 'Admin', 'Marketing Manager', 'Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2', 'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder', 'QA - OIC', 'Senior QA', 'QA'];
        foreach ([
            'CEO' => array_slice($expect, 1),
            'Admin' => ['Admin', 'Marketing Manager', 'Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2', 'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder', 'QA - OIC', 'Senior QA', 'QA'],
            'Marketing - OIC' => ['Marketing - OIC', 'Senior Marketing', 'Marketing Staff 1', 'Marketing Staff 2', 'Marketing Staff 3', 'Marketing Assistant - OIC', 'Marketing Assistant 1', 'Marketing Assistant 2', 'Marketing Assistant 3', 'Data Encoder - OIC', 'Senior Data Encoder', 'Data Encoder 2', 'Data Encoder'],
            'Marketing Staff 1' => [],
        ] as $role => $creatable) {
            $j = $this->api('GET', 'roles', null, $this->person('likha', $role))->assertOk()->json();
            $this->assertSame(['roles' => $expect, 'creatable_by_actor' => $creatable], $j, $role);
        }
    }

    public function test_the_chart_edit_bodies_agreed_with_the_bot(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1');
        $fill = fn (array $b, array $ids) => json_decode(str_replace(array_map(fn ($k) => '"' . $k . '"', array_keys($ids)), array_values($ids),
            json_encode($b)), true);

        $add = $this->api('POST', 'chart/boxes', self::CHART_BODIES['add'][2], $ceo)->assertOk()->json('chart');
        $box = $add['boxes'][0]['id'];
        $this->assertSame(['v', 'version', 'boxes'], array_keys($add));
        $this->assertSame(['id', 'title', 'parent_id', 'user_id'], array_keys($add['boxes'][0]));
        $v = fn () => $this->api('GET', 'chart', null, $ceo)->json('chart.version');
        $send = function (string $name, array $ids = []) use ($ceo, $fill, $v) {
            [$method, $path, $body] = self::CHART_BODIES[$name];
            $body = $fill($body, $ids + ['{user}' => 0]);
            $body['version'] = $v();

            return $this->api($method, str_replace('{box}', $ids['{box}'] ?? '', $path), $body, $ceo);
        };
        $send('rename', ['{box}' => $box])->assertOk();
        $send('move under', ['{box}' => $box])->assertOk();
        $this->assertSame($m->id, $send('fill', ['{box}' => $box, '{user}' => $m->id])->assertOk()->json('chart.boxes.0.user_id'));
        $box2 = $this->api('POST', 'chart/boxes', ['title' => 'Two', 'parent_id' => null, 'add_key' => str_repeat('e', 32), 'version' => $v()], $ceo)->json('chart.boxes.1.id');
        $this->assertSame($m->id, $send('move person', ['{box2}' => '"' . $box2 . '"', '{user}' => $m->id])->assertOk()->json('chart.boxes.1.user_id'));
        $send('empty', ['{box}' => $box2])->assertOk();
        $send('remove', ['{box}' => $box2])->assertOk();
        $send('remove', ['{box}' => $box])->assertOk();
        $this->assertSame([], $this->api('GET', 'chart', null, $ceo)->json('chart.boxes'));
        $send('import')->assertOk();
        $this->assertSame('CEO', $this->api('GET', 'chart', null, $ceo)->json('chart.boxes.0.title'));
        // A patch with two fields at once, or none, is refused.
        $this->assertError($this->api('PATCH', 'chart/boxes/aaaaaaaaaaaa', ['title' => 'X', 'user_id' => null, 'version' => $v()], $ceo), 422, 'invalid');
        $this->assertError($this->api('PATCH', 'chart/boxes/aaaaaaaaaaaa', ['version' => $v()], $ceo), 422, 'invalid');
        $this->assertError($this->api('PATCH', 'chart/boxes/aaaaaaaaaaaa', ['title' => 'No version'], $ceo), 422, 'invalid');
    }

    public function test_etag_and_if_none_match_give_304_for_users_and_chart(): void
    {
        $ceo = $this->person('likha', 'CEO');
        foreach (['users', 'chart'] as $path) {
            $first = $this->api('GET', $path, null, $ceo)->assertOk();
            $etag = $first->headers->get('ETag');
            $this->assertMatchesRegularExpression('/^"[0-9a-f]{40}"$/', (string) $etag);
            $again = $this->api('GET', $path, null, $ceo, ['headers' => ['If-None-Match' => $etag]]);
            $again->assertStatus(304);
            $this->assertSame('', $again->getContent());
        }
        $etag = $this->api('GET', 'users', null, $ceo)->headers->get('ETag');
        $this->person('likha', 'Marketing Staff 1');
        $this->api('GET', 'users', null, $ceo, ['headers' => ['If-None-Match' => $etag]])->assertOk();
    }

    public function test_the_signer_binding_one_companys_secret_never_acts_as_another_companys_person(): void
    {
        $likhaCeo = $this->person('likha', 'CEO');
        $answer = $this->api('GET', 'users', null, $likhaCeo, ['co' => 'incepxion']);
        $this->assertError($answer, 401, 'unauthorized');
        $bad = $this->api('GET', 'users', null, $likhaCeo, ['signature' => 'v1=' . str_repeat('f', 64)]);
        $this->assertSame($bad->getContent(), $answer->getContent(), 'the same body as a bad signature');
        $this->api('GET', 'users', null, $likhaCeo, ['co' => 'likha'])->assertOk();
    }

    public function test_a_body_change_a_get_with_a_body_or_an_escaped_path_is_refused(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1');
        $this->assertError($this->api('PATCH', "users/{$m->id}", ['name' => 'A'], $ceo, ['sign_body' => '{"name":"B"}']), 401, 'unauthorized');
        $this->assertError($this->api('GET', 'users', '{}', $ceo), 401, 'unauthorized');
        $this->assertError($this->api('GET', 'users%2F1', null, $ceo), 401, 'unauthorized');
        $this->assertError($this->api('GET', 'users', null, $ceo, ['sign_method' => 'POST']), 401, 'unauthorized');
    }

    public function test_errors_carry_error_and_message(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $j = $this->assertError($this->api('GET', 'users/999999', null, $ceo), 404, 'not_found');
        $this->assertSame(['error', 'message'], array_keys($j));
        $this->assertError($this->api('POST', 'users', '[1,2]', $ceo), 422, 'invalid');
        $this->assertError($this->api('POST', 'users', 'not json', $ceo), 422, 'invalid');
    }

    public function test_no_response_serializer_can_include_a_password_its_copy_or_the_remember_token(): void
    {
        $this->assertSame(['id', 'name', 'email', 'company', 'role', 'active', 'google_linked', 'updated_at'], UserShape::FIELDS);
        $files = [
            'app/Services/SiteIdentity/UserShape.php',
            'app/Services/SiteIdentity/IdentityResponse.php',
            'app/Services/SiteIdentity/IdentityError.php',
            'app/Http/Controllers/SiteIdentity/SiteIdentityController.php',
            'app/Support/OrgChart/OrgChartStore.php',
        ];
        foreach ($files as $file) {
            $src = file_get_contents(base_path($file));
            foreach (['/password_plain/', '/remember_token/', "/'password'\s*=>/", '/->password\b/', '/\$user->password/'] as $re) {
                $this->assertDoesNotMatchRegularExpression($re, $src, "{$file} {$re}");
            }
        }
        // The people reads select named columns only, never the password, its copy or the token.
        $people = file_get_contents(base_path('app/Services/SiteIdentity/People.php'));
        $this->assertMatchesRegularExpression("/\\\$cols = \['id', 'name', 'email', 'updated_at'\];/", $people);
        $this->assertStringContainsString("->get(['user_id', 'name', 'role', 'status', 'updated_at'])", $people);
    }

    public function test_a_server_with_one_company_signs_with_its_own_secrets(): void
    {
        DB::table('app_settings')->where('key', 'like', 'company.%')->delete();
        config(['company.rows' => false, 'company.default' => 'incepxion']);
        Company::flush();
        $u = \App\Models\User::create(['name' => 'Solo', 'email' => 'solo@example.test', 'password' => self::PASSWORD]);
        DB::table('employee_profiles')->where('user_id', $u->id)->update(['role' => 'CEO']);
        $this->assertTrue(Company::single());
        $this->assertSame('incepxion', $this->signIn('solo@example.test', o: ['secret' => self::INCEPXION_SECRET])->assertOk()->json('user.company'));
        $this->api('GET', 'users', null, $u, ['secret' => self::INCEPXION_SECRET])->assertOk();
    }
}
