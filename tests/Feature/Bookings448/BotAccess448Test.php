<?php

namespace Tests\Feature\Bookings448;

use App\Models\Appointment;
use App\Models\User;

require_once __DIR__ . '/Bot448TestCase.php';

/**
 * Spec 448 story 3: a page the bot user cannot see, a person without the Bookings right, another company, a deactivated
 * person or an unsigned call get the same refusal as on the site's own endpoints, on every new route; nothing is read
 * or written for them.
 */
class BotAccess448Test extends Bot448TestCase
{
    /** [method, web path, api path, query or body] of every new route. */
    private function routes(string $page = self::PAGE): array
    {
        return [
            ['GET', '/bookings/data/schedule', '/schedule', ['page' => $page, 'date' => self::DAY]],
            ['GET', '/bookings/data/list', '/list', ['page' => $page]],
            ['GET', '/bookings/data/attention', '/attention', ['page' => $page]],
            ['GET', '/bookings/data/slots', '/slots', ['page' => $page, 'date' => self::DAY, 'service' => 'Cleaning']],
            ['POST', '/bookings/blocks', '/blocks', ['page' => $page, 'date' => self::DAY, 'staff' => $this->reyes->id, 'start' => '15:00', 'end' => '16:00']],
            ['GET', '/bookings/raw', '/raw', ['page' => $page]],
            ['POST', '/bookings/raw/fields', '/raw/fields', ['page' => $page, 'action' => 'reset']],
            ['POST', '/bookings/raw/preview', '/raw/preview', ['page' => $page, 'json' => '[]']],
        ];
    }

    /** Every route for $as: the site's status and the bot's are $status; the bot's error is $code. */
    private function refusedEverywhere(User $as, int $status, string $code, string $page = self::PAGE): void
    {
        foreach ($this->routes($page) as [$method, $web, $api, $in]) {
            $query = http_build_query($in, '', '&', PHP_QUERY_RFC3986);
            $w = $method === 'GET' ? $this->actingAs($as)->get($web . '?' . $query) : $this->actingAs($as)->post($web, $in);
            $b = $method === 'GET' ? $this->bot('GET', $api . '?' . $query, $as) : $this->bot('POST', $api, $as, $in);
            $this->assertSame([$status, $status], [$w->status(), $b->status()], $api . ': ' . $b->getContent());
            $this->assertSame($code, $b->json('error'), $api);
            $this->assertArrayNotHasKey('data', (array) $b->json(), $api);
            $this->assertStringNotContainsString('Isabel', $b->getContent(), $api);
        }
    }

    public function test_the_permission_map_decides_on_every_route(): void
    {
        $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $staff = $this->person('likha', 'Marketing');
        $this->navDenies('Marketing');
        $this->refusedEverywhere($staff, 403, 'forbidden');
        $this->assertSame(0, Appointment::where('source', Appointment::BLOCK)->count());
    }

    public function test_another_company_never_reaches_likhas_page(): void
    {
        $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $theirs = $this->person('incepxion', 'CEO');
        // Incepxion takes orders: no bookings at all.
        $this->refusedEverywhere($theirs, 404, 'not_found');
        // As an Appointments company with its own page it still never reaches Likha's.
        $this->seedPage('Sol Clinic', '6001', 'incepxion');
        $this->refusedEverywhere($theirs, 404, 'not_found');
        $this->assertSame(0, Appointment::where('source', Appointment::BLOCK)->count());
        // Its own page reads only its own rows.
        $this->assertSame(0, $this->bot('GET', '/list?page=Sol%20Clinic', $theirs)->assertOk()->json('total'));
        $this->assertStringNotContainsString('Isabel', $this->bot('GET', '/raw?page=Sol%20Clinic', $theirs)->assertOk()->getContent());
    }

    public function test_a_team_member_reaches_only_the_team_pages(): void
    {
        $this->fbPage('Sol Spa', '5002');
        $this->navAllows('Marketing');
        $lead = $this->person('likha', 'Marketing - OIC');
        $staff = $this->person('likha', 'Marketing', name: 'Sam Staff');
        $this->w($this->ceo, 'PUT', 'chart', ['mode' => 'roles', 'roles' => ['CEO' => 'ceo', 'Marketing - OIC' => 'team-leader', 'Marketing' => 'staff']])->assertOk();
        $top = $this->box($this->ceo, 'CEO');
        $this->fill($this->ceo, $top, $this->ceo);
        $t = $this->box($this->ceo, 'Team Leader', $top);
        $this->level($this->ceo, $t, 'team-leader')->assertOk();
        $this->fill($this->ceo, $t, $lead);
        $s = $this->box($this->ceo, 'Staff', $t);
        $this->level($this->ceo, $s, 'staff')->assertOk();
        $this->fill($this->ceo, $s, $staff);
        $this->team($this->ceo, $t, ['name' => 'Spa', 'pages' => ['Sol Spa']])->assertOk();
        $this->book(['date' => self::DAY, 'time' => '10:00 AM']);

        $this->refusedEverywhere($staff, 404, 'not_found');
        $this->refusedEverywhere($this->ceo, 404, 'not_found', 'No Such Page');
        $this->bot('GET', '/list?page=Luna%20Dental', $this->ceo)->assertOk(); // the CEO sees Luna Dental
    }

    public function test_a_deactivated_person_or_an_unsigned_call_is_refused(): void
    {
        $gone = $this->person('likha', 'CEO', status: 'Inactive');
        foreach ($this->routes() as [$method, , $api, $in]) {
            $b = $method === 'GET' ? $this->bot('GET', $api . '?' . http_build_query($in, '', '&', PHP_QUERY_RFC3986), $gone) : $this->bot('POST', $api, $gone, $in);
            $b->assertForbidden()->assertJsonPath('error', 'forbidden');
            $u = $this->api($method, 'bookings' . $api, $method === 'GET' ? null : $in, $this->ceo, ['signature' => 'v1=' . str_repeat('0', 64)]);
            $this->assertSame(401, $u->status(), $api);
        }
        $this->assertSame(0, Appointment::count());
    }
}
