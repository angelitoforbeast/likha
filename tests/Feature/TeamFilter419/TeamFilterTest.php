<?php

namespace Tests\Feature\TeamFilter419;

use App\Models\User;
use App\Support\OrgChart\TeamFilter;
use App\Support\OrgChart\TeamScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

require_once __DIR__ . '/TeamFilter419TestCase.php';

/**
 * Spec 419 amendment 2: TeamFilter itself (the teams a person reaches, the narrowing by name and by page id, the request's
 * ids) and who gets the filter.
 */
class TeamFilterTest extends TeamFilter419TestCase
{
    /** @return list<string> the team ids */
    private static function ids(array $teams): array
    {
        return array_column($teams, 'id');
    }

    private function sees(User $user, bool $ids = false): ?array
    {
        Auth::setUser($user->fresh());

        return $ids ? TeamScope::byChartIds() : TeamScope::byChart();
    }

    public function test_the_teams_a_person_reaches(): void
    {
        $this->switchOn();
        // Every page: every team, in chart order, with its pages and name.
        $this->assertSame([['id' => self::A, 'name' => 'Alpha', 'pages' => [self::I]], ['id' => self::B, 'name' => 'Beta', 'pages' => [self::I2]]],
            TeamFilter::teamsFor($this->ceo, null));
        $this->assertSame([self::A, self::B], self::ids(TeamFilter::teamsFor($this->manager, $this->sees($this->manager))));
        $this->assertSame([self::A], self::ids(TeamFilter::teamsFor($this->staff, $this->sees($this->staff))));
        $this->assertSame([self::B], self::ids(TeamFilter::teamsFor($this->staffB, $this->sees($this->staffB))));
        $this->assertSame([], TeamFilter::teamsFor($this->oic, $this->sees($this->oic)));
        // A spelling of the page name (case, spaces) still matches.
        $this->assertSame([self::B], self::ids(TeamFilter::teamsFor($this->ceo, ['shop  i2'])));
    }

    public function test_the_filter_shows_only_for_people_spanning_two_teams(): void
    {
        $this->switchOn();
        $this->assertTrue(TeamFilter::shows($this->ceo, $this->sees($this->ceo)));
        $this->assertTrue(TeamFilter::shows($this->manager, $this->sees($this->manager)));
        $this->assertFalse(TeamFilter::shows($this->staff, $this->sees($this->staff)));
        $this->assertFalse(TeamFilter::shows($this->oic, $this->sees($this->oic)));
        $this->assertFalse(TeamFilter::shows(null, null));
        // A role with "Sees all pages" (a Data Encoder, on by default) sees every page while the switch is on: the filter.
        $encoder = $this->userOf('incepxion', 'Data Encoder');
        $this->assertNull($this->sees($encoder));
        $this->assertTrue(TeamFilter::shows($encoder, null));
        // A company whose chart has one team: no filter for anyone.
        $this->assertFalse(TeamFilter::shows($this->ceo, [self::I]));
    }

    public function test_apply_only_narrows(): void
    {
        // Every page in: the picked teams' pages.
        $this->assertSame([self::I2], TeamFilter::apply(null, [self::B], $this->ceo));
        $this->assertSame([self::I, self::I2], TeamFilter::apply(null, [self::A, self::B], $this->ceo));
        // A list in: the part of it in the picked teams.
        $this->assertSame([self::I], TeamFilter::apply([self::I, self::I2], [self::A], $this->manager));
        $this->assertSame([self::I2], TeamFilter::apply([self::I, self::I2, self::L], [self::B], $this->manager));
        // No valid team: unchanged ("All teams").
        $this->assertNull(TeamFilter::apply(null, [], $this->ceo));
        $this->assertNull(TeamFilter::apply(null, ['b99999999999', 'nope'], $this->ceo));
        $this->assertSame([self::I, self::I2], TeamFilter::apply([self::I, self::I2], ['forged'], $this->manager));
        // A team the person does not reach never widens: team A's staff picking team B keeps team A's pages.
        $this->assertSame([self::I], TeamFilter::apply([self::I], [self::B], $this->staff));
        $this->assertSame([self::I], TeamFilter::apply([self::I], [self::A, self::B], $this->staff));
        // None in: none out.
        $this->assertSame([], TeamFilter::apply([], [self::A], $this->oic));
    }

    public function test_apply_ids_only_narrows(): void
    {
        $this->assertSame(['2002'], TeamFilter::applyIds(null, [self::B], $this->ceo));
        $this->assertSame(['2001', '2002'], TeamFilter::applyIds(null, [self::B, self::A], $this->ceo));
        $this->assertSame(['2001'], TeamFilter::applyIds(['2001', '2002'], [self::A], $this->manager));
        $this->assertSame(['2001'], TeamFilter::applyIds(['2001'], [self::B], $this->staff));
        $this->assertNull(TeamFilter::applyIds(null, ['forged'], $this->ceo));
        $this->assertSame(['2001', '2002'], TeamFilter::applyIds(['2001', '2002'], [], $this->manager));
        $this->assertSame([], TeamFilter::applyIds([], [self::A], $this->oic));
    }

    public function test_the_ids_a_request_asks_for(): void
    {
        $this->assertSame([self::A, self::B], TeamFilter::requested(Request::create('/x', 'GET', ['teams' => [self::A, self::B, self::A]])));
        $this->assertSame([self::A, self::B], TeamFilter::requested(Request::create('/x', 'GET', ['teams' => self::A . ',' . self::B])));
        $r = Request::create('/x', 'GET');
        $r->headers->set(TeamFilter::HEADER, ' ' . self::B . ' , ' . self::A);
        $this->assertSame([self::B, self::A], TeamFilter::requested($r));
        // Not ids: dropped (no tags, no paths, no nested arrays).
        $this->assertSame(['ok-1'], TeamFilter::requested(Request::create('/x', 'GET', ['teams' => ['<b>x</b>', '../x', ['a'], 'ok-1', '']])));
        $this->assertSame([], TeamFilter::requested(Request::create('/x', 'GET')));
        $this->assertCount(50, TeamFilter::requested(Request::create('/x', 'GET', ['teams' => array_map(fn ($n) => "t{$n}", range(1, 80))])));
    }

    public function test_team_scope_picked_follows_the_request_and_never_widens(): void
    {
        $this->switchOn();
        $picked = function (User $u, array $ids, bool $byId = false) {
            Auth::setUser($u->fresh());
            $this->app->instance('request', Request::create('/x', 'GET', $ids === [] ? [] : ['teams' => $ids]));
            TeamFilter::flush();

            return $byId ? TeamScope::pickedIds(TeamScope::byChartIds()) : TeamScope::picked(TeamScope::byChart());
        };
        $this->assertNull($picked($this->ceo, []));
        $this->assertSame([self::I2], $picked($this->ceo, [self::B]));
        $this->assertSame([self::I], $picked($this->manager, [self::A]));
        $this->assertSame([self::I], $picked($this->staff, [self::B]));
        $this->assertSame([], $picked($this->oic, [self::A, self::B]));
        $this->assertSame(['2002'], $picked($this->manager, [self::B], true));
        $this->assertSame(['2001'], $picked($this->staff, [self::B], true));
        Auth::forgetUser();
        $this->app->instance('request', Request::create('/x', 'GET', ['teams' => [self::B]]));
        $this->assertNull(TeamScope::picked(null));
    }

    public function test_no_team_and_no_chart_read_while_the_identity_switch_is_off(): void
    {
        \Illuminate\Support\Facades\DB::table('app_settings')->where('key', 'site_identity.enabled')->update(['value' => '0']);
        TeamFilter::flush();
        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->assertSame([], TeamFilter::teamsFor($this->ceo, null));
        $this->assertFalse(TeamFilter::shows($this->ceo, null));
        $this->assertSame(['Shop I'], TeamFilter::apply(['Shop I'], [self::B], $this->ceo), 'no team: unchanged');
        $sql = implode("\n", array_map(fn ($q) => json_encode($q['bindings']), \Illuminate\Support\Facades\DB::getQueryLog()));
        $this->assertStringNotContainsString('org_chart', $sql);
    }

    public function test_a_page_line_for_the_filter_is_written_only_when_the_filter_was_drawn(): void
    {
        $this->app->instance('request', Request::create('/x'));
        TeamFilter::flush();
        $this->assertSame('', TeamFilter::onPage('carry();'));
        TeamFilter::markDrawn();
        $this->assertSame('carry();', TeamFilter::onPage('carry();'));
        $this->app->instance('request', Request::create('/y'));
        $this->assertSame('', TeamFilter::onPage('carry();'), 'per request');
    }
}
