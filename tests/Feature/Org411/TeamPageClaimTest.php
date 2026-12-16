<?php

namespace Tests\Feature\Org411;

use App\Support\OrgChart\TeamScope;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 411 amendment 2: POST chart/team-pages/claim. A Page the actor connected on the bot joins the actor's team when
 * the actor sits in a team (their box is the team box or under it), the team lists its pages and no team holds the
 * page; else nothing changes and the answer says why (held, no_team, all_pages). Same signing, company scoping, lock
 * and version rules as the other chart writes; idempotent.
 */
class TeamPageClaimTest extends Org411TestCase
{
    private function claim($actor, array $body, array $o = [])
    {
        return $this->api('POST', 'chart/team-pages/claim', $body, $actor, $o);
    }

    private function teamPages(string $box): mixed
    {
        return $this->stored()['org']['boxes'][$box]['team']['pages'] ?? null;
    }

    public function test_S_411_A2_added_then_held_and_idempotent(): void
    {
        $this->pages();
        [$ceo, , $staffA, $staffB, $a, $b] = $this->teams();
        $this->team($ceo, $a, ['name' => 'A', 'pages' => ['shop walang id']])->assertOk();
        $this->team($ceo, $b, ['name' => 'B', 'pages' => ['testosterone plus']])->assertOk();

        // A company page in no team: added to the actor's team, under its own name; the chart's version moves on.
        $v = $this->ver();
        $this->assertSame(['added' => true, 'team_box_id' => $a], $this->claim($staffA, ['facebook_page_id' => '1003', 'name' => 'beta fb'])->assertOk()->json());
        $this->assertSame(['Beta FB', 'Shop Walang ID'], $this->teamPages($a));
        $this->assertSame($v + 1, $this->ver());
        $this->assertSame(['Beta FB', 'Shop Walang ID'], TeamScope::names(\App\Support\OrgChart\TeamPages::visibleTo($staffA->id, 'likha'), ['Beta FB', 'Shop Walang ID']));

        // The same claim again: nothing changes (held by the actor's own team); the version stays.
        $this->assertSame(['added' => false, 'reason' => 'held', 'team_box_id' => $a], $this->claim($staffA, ['facebook_page_id' => '1003', 'name' => 'Beta FB'])->assertOk()->json());
        $this->assertSame($v + 1, $this->ver());

        // Another team's member: held by team A, nothing changes.
        $this->assertSame(['added' => false, 'reason' => 'held', 'team_box_id' => $a], $this->claim($staffB, ['facebook_page_id' => '1003', 'name' => 'Beta FB'])->assertOk()->json());
        $this->assertSame(['Testosterone Plus'], $this->teamPages($b));

        // A page the company list does not have yet (just connected): added by the given name (spaces tidied).
        $this->assertSame(['added' => true, 'team_box_id' => $b], $this->claim($staffB, ['facebook_page_id' => 1099, 'name' => '  Brand   New Shop '])->assertOk()->json());
        $this->assertSame(['Brand New Shop', 'Testosterone Plus'], $this->teamPages($b));
        $this->assertSame(['added' => false, 'reason' => 'held', 'team_box_id' => $b], $this->claim($staffA, ['facebook_page_id' => '1099', 'name' => 'brand new shop'])->assertOk()->json());
    }

    public function test_S_411_A2_no_team_and_all_pages(): void
    {
        $this->pages();
        [$ceo, $manager, $staffA, $staffB, $a, $b] = $this->teams();
        $this->team($ceo, $a, ['name' => 'A', 'pages' => ['shop walang id']])->assertOk();
        $this->team($ceo, $b, ['name' => 'B', 'pages' => 'all'])->assertOk();
        $v = $this->ver();

        // The Manager's box holds no team (team A is under it); the CEO is on top; a person in no box: no team.
        foreach ([$manager, $ceo, $this->person('likha', 'Marketing')] as $p) {
            $this->assertSame(['added' => false, 'reason' => 'no_team', 'team_box_id' => null], $this->claim($p, ['facebook_page_id' => '1003', 'name' => 'Beta FB'])->assertOk()->json());
        }
        // An "all pages" team: nothing to add.
        $this->assertSame(['added' => false, 'reason' => 'all_pages', 'team_box_id' => $b], $this->claim($staffB, ['facebook_page_id' => '1099', 'name' => 'Brand New Shop'])->assertOk()->json());
        // A company page an "all pages" team holds is held by it.
        $this->assertSame(['added' => false, 'reason' => 'held', 'team_box_id' => $b], $this->claim($staffA, ['facebook_page_id' => '1003', 'name' => 'Beta FB'])->assertOk()->json());
        $this->assertSame($v, $this->ver());
        $this->assertSame(['Shop Walang ID'], $this->teamPages($a));
    }

    public function test_S_411_A2_version_company_and_untrusted_input(): void
    {
        $this->pages();
        [$ceo, , $staffA, , $a] = $this->teams();
        $this->team($ceo, $a, ['name' => 'A', 'pages' => ['shop walang id']])->assertOk();
        $v = $this->ver();

        // A version, when sent, is checked as on every chart write.
        $stale = $this->refusal($this->claim($staffA, ['facebook_page_id' => '1003', 'name' => 'Beta FB', 'version' => $v - 1]), 409, 'stale_chart');
        $this->assertSame($v, $stale['chart']['version']);
        $this->assertSame(['Shop Walang ID'], $this->teamPages($a));
        $this->claim($staffA, ['facebook_page_id' => '1003', 'name' => 'Beta FB', 'version' => $v])->assertOk()->assertJson(['added' => true]);

        // Another company's page (by its id, or a name tagged to it): refused, nothing changes.
        $this->refusal($this->claim($staffA, ['facebook_page_id' => '2001', 'name' => 'Some Name']), 422, 'chart_refused');
        $v = $this->ver();
        // The wrong company's signature.
        $this->refusal($this->claim($staffA, ['facebook_page_id' => '1001', 'name' => 'Alpha FB'], ['co' => 'incepxion']), 401, 'unauthorized');

        // Untrusted input: ids are digits, names 1 to 255 characters of text.
        foreach ([[], ['name' => 'X'], ['facebook_page_id' => 'abc', 'name' => 'X'], ['facebook_page_id' => '-1', 'name' => 'X'], ['facebook_page_id' => str_repeat('9', 33), 'name' => 'X'],
            ['facebook_page_id' => ['1'], 'name' => 'X'], ['facebook_page_id' => '1001'], ['facebook_page_id' => '1001', 'name' => '   '], ['facebook_page_id' => '1001', 'name' => str_repeat('n', 256)],
            ['facebook_page_id' => '1001', 'name' => "bad\x01name"], ['facebook_page_id' => '1001', 'name' => 12]] as $body) {
            $this->refusal($this->claim($staffA, $body), 422, 'invalid');
        }
        $this->assertSame($v, $this->ver());
    }

    /** The CPP and timeline reads narrow a page-name column in SQL by the CPP key (no case, no whitespace). */
    public function test_S_411_A1_team_scope_narrows_by_key(): void
    {
        Schema::create('t411_pages', fn (Blueprint $t) => $t->string('page_name')->nullable());
        DB::table('t411_pages')->insert([['page_name' => " Shop  Walang\tID "], ['page_name' => 'shop walang id'], ['page_name' => 'Beta FB'], ['page_name' => null]]);
        $q = fn (?array $team) => TeamScope::narrow(DB::table('t411_pages'), 'page_name', $team)->orderBy('page_name')->pluck('page_name')->all();

        $this->assertSame([" Shop  Walang\tID ", 'shop walang id'], $q(['Shop Walang ID']));
        $this->assertSame([], $q([]));
        $this->assertCount(4, $q(null));
        $this->assertSame(['Shop Walang ID' => 1], TeamScope::byPage(['shop walang id'], ['Shop Walang ID' => 1, 'Beta FB' => 2]));
        $this->assertTrue(TeamScope::has(null, 'anything'));
        $this->assertFalse(TeamScope::has([], 'Beta FB'));
    }
}
