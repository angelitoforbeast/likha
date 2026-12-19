<?php

namespace Tests\Feature\Bookings446;

require_once __DIR__ . '/Views446TestCase.php';

/**
 * Spec 446 story 8: the views show only the pages the person can see (the permission map of /bookings and the org
 * chart's team pages); another company never sees anything.
 */
class AccessTest extends Views446TestCase
{
    private const VIEWS = ['schedule' => ['date' => self::DAY], 'list' => [], 'attention' => [], 'slots' => ['date' => self::DAY, 'service' => 'Cleaning']];

    public function test_the_permission_map_decides_who_reads_the_views(): void
    {
        $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $staff = $this->person('likha', 'Marketing');
        $this->navAllows('Marketing');
        foreach (self::VIEWS as $name => $q) $this->read($name, $q, $staff)->assertOk();
        $this->navDenies('Marketing');
        foreach (self::VIEWS as $name => $q) $this->read($name, $q, $staff)->assertForbidden();
    }

    public function test_another_company_never_sees_anything(): void
    {
        $a = $this->book(['date' => self::DAY, 'time' => '10:00 AM']);
        $this->set($a->id, ['clash' => true]);
        $this->appointmentsCompany('incepxion');
        $this->fbPage('Other Clinic', '6001', 'incepxion');
        $theirs = $this->person('incepxion', 'CEO');
        foreach (self::VIEWS as $name => $q) $this->read($name, $q, $theirs)->assertNotFound();
        // Their own page reads only their rows: none of Likha's.
        $mine = fn ($name, $q) => $this->actingAs($theirs)->getJson('/bookings/data/' . $name . '?' . http_build_query($q + ['page' => 'Other Clinic']));
        $this->assertSame(0, $mine('list', [])->assertOk()->json('total'));
        $this->assertSame(0, $mine('attention', [])->assertOk()->json('total'));
        $this->assertSame([[], []], [$mine('schedule', ['date' => self::DAY])->assertOk()->json('cards'), $mine('schedule', ['date' => self::DAY])->json('columns')]);
        $this->assertStringNotContainsString('Isabel', $mine('list', [])->getContent());
    }

    public function test_a_team_member_reads_only_the_team_pages(): void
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

        foreach (self::VIEWS as $name => $q) $this->read($name, $q, $staff)->assertNotFound()->assertJsonPath('error', 'not_found');
        foreach (self::VIEWS as $name => $q) $this->read($name, $q)->assertOk(); // the CEO sees Luna Dental
        $this->read('list', ['page' => 'No Such Page'])->assertNotFound();
    }
}
