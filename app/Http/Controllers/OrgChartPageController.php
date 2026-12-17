<?php

namespace App\Http\Controllers;

use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\People;
use App\Support\Company;
use App\Support\OrgChart\ChartEditor;
use App\Support\OrgChart\ChartPeople;
use App\Support\OrgChart\OrgChart;
use App\Support\OrgChart\OrgChartStore;
use App\Support\OrgChart\TeamPages;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Spec 379 S-379.D: /org-chart, the company's org chart on the site. A CEO or an Admin sees and edits their own
 * company's chart (anyone else: 404). Every change goes through OrgChartStore, the same writes as the bot's API, with
 * the version the page loaded: a stale save answers 409 and the page says "Someone else changed the chart. Reload."
 * without clearing what was typed.
 *
 * Spec 389: also a Manager (role on a manager level, sitting in a box), who edits only below their own box; levels,
 * the role map, box levels and teams with their pages (ChartEditor decides who changes what, inside the store's lock).
 * Every answer carries the chart and its org part.
 */
class OrgChartPageController extends Controller
{

    /**
     * Spec 413: the canvas (as the bot's spec 104). The page gets the chart, its org part, the company's pages for the team
     * picker (spec 411's list: pages without a Facebook id too) and what this person may change, so it shows only the
     * controls they can use; the store and ChartEditor still decide every change.
     */
    public function index()
    {
        [$co, $editor] = $this->company();
        [$chart, $version] = OrgChartStore::read($co);
        $below = $chart === null ? null : $editor->managerBox($chart);
        // Spec 419b: one read of the people: their names for the boxes, their roles for People not on the chart.
        $picker = ChartPeople::picker($co);

        return view('org-chart.index', [
            'company' => Company::name($co),
            'unreadable' => $chart === null,
            'chart' => $chart === null ? null : OrgChartStore::view($chart, $version),
            'org' => $chart === null ? null : OrgChartStore::orgView($chart, $co),
            'pages' => $chart === null ? [] : TeamPages::pickerList($chart, $co),
            'rights' => $chart === null ? null : [
                'boxes' => $editor->managesBoxes() ? 'all' : ($below !== null ? 'below' : 'none'),
                'org' => $editor->isTop() ? 'all' : ($below !== null ? 'below' : 'none'),
                'levels' => $editor->isTop(),
                'below' => $below,
                'level' => $chart->roleLevel($editor->role),
            ],
            'people' => array_column($picker, 'name', 'id'),
            'personRoles' => array_column($picker, 'role', 'id'),
            // Spec 419b: whose browser remembers the folded branches.
            'me' => (int) Auth::id(),
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        return $this->write(fn (string $co, array $body, ChartEditor $e) => OrgChartStore::add($co, $body, $e), $request);
    }

    public function patch(Request $request, string $box): JsonResponse
    {
        return $this->write(fn (string $co, array $body, ChartEditor $e) => OrgChartStore::patch($co, $box, $body, $e), $request);
    }

    public function remove(Request $request, string $box): JsonResponse
    {
        return $this->write(fn (string $co, array $body, ChartEditor $e) => OrgChartStore::remove($co, $box, $body, $e), $request);
    }

    public function move(Request $request): JsonResponse
    {
        return $this->write(fn (string $co, array $body, ChartEditor $e) => OrgChartStore::move($co, $body, $e), $request);
    }

    /** Spec 419b: where boxes were dragged ({positions}) or "Tidy up" ({reset: true}). */
    public function layout(Request $request): JsonResponse
    {
        return $this->write(fn (string $co, array $body, ChartEditor $e) => OrgChartStore::layout($co, $body, $e), $request);
    }

    /** Spec 389: the levels (Owner and CEO). */
    public function levels(Request $request): JsonResponse
    {
        return $this->write(fn (string $co, array $body, ChartEditor $e) => OrgChartStore::levels($co, $body, $e), $request);
    }

    /** Spec 389: the role map (Owner and CEO). */
    public function roles(Request $request): JsonResponse
    {
        return $this->write(fn (string $co, array $body, ChartEditor $e) => OrgChartStore::roles($co, $body, $e), $request);
    }

    /**
     * Spec 411 amendment 3: turns the company's "Page access follows the org chart" switch on or off (Owner and CEO;
     * else 403). Body {on: bool}. Answer {page_access_by_chart: bool}.
     */
    public function pageAccess(Request $request): JsonResponse
    {
        [$co, $editor] = $this->company();
        if (!$editor->isTop()) return (new IdentityError('forbidden'))->render();
        $on = $request->json('on');
        if (!is_bool($on)) return IdentityError::invalid('Send on: true or false.')->render();
        \App\Support\OrgChart\TeamPages::setByChart($co, $on);

        return response()->json(['page_access_by_chart' => \App\Support\OrgChart\TeamPages::byChart($co)]);
    }

    /** Spec 419 amendment 3: the history this person may see (?kind=chart|role|switch|role_access), newest first. */
    public function history(Request $request): JsonResponse
    {
        [$co, $editor] = $this->company();
        [$chart] = OrgChartStore::read($co);
        $kind = $request->query('kind');
        $kind = is_string($kind) && in_array($kind, ['chart', 'role', 'switch', 'role_access'], true) ? $kind : null;

        return response()->json(['history' => \App\Support\OrgChart\ChartLog::visible($co, $editor, $chart, $kind)]);
    }

    /**
     * The signed-in user's company and editor, when they may edit its chart (CEO, Owner, Admin, or a Manager of it);
     * else 404.
     *
     * @return array{0: string, 1: ChartEditor}
     */
    private function company(): array
    {
        $user = Auth::user();
        if (!\App\Services\SiteIdentity\IdentitySwitch::enabled()) abort(404); // off: the site as before 379
        if ($user === null || People::inactive($user->employeeProfile?->status)) abort(404);
        $co = Company::ofUser($user);
        $editor = ChartEditor::of((int) $user->id, $user->employeeProfile?->role);
        if (!$editor->managesBoxes()) {
            [$chart] = OrgChartStore::read($co);
            if ($chart === null || !$editor->mayEdit($chart)) abort(404);
        }

        return [$co, $editor];
    }

    private function write(Closure $change, Request $request): JsonResponse
    {
        [$co, $editor] = $this->company();
        try {
            /** @var OrgChart $chart */
            [$chart, $version] = $change($co, (array) $request->json()->all(), $editor);

            return response()->json(['chart' => OrgChartStore::view($chart, $version), 'org' => OrgChartStore::orgView($chart, $co)]);
        } catch (IdentityError $e) {
            return $e->render();
        } catch (Throwable $e) {
            \App\Http\Middleware\SiteIdentityGuard::logException('org chart page write failed', $e, 'org-chart');

            return (new IdentityError('unavailable'))->render();
        }
    }

}
