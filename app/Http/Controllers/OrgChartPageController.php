<?php

namespace App\Http\Controllers;

use App\Services\SiteIdentity\IdentityError;
use App\Services\SiteIdentity\People;
use App\Support\AccountRoles;
use App\Support\Company;
use App\Support\OrgChart\OrgChartStore;
use App\Support\UserCompanies;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Spec 379 S-379.D: /org-chart, the company's org chart on the site. A CEO or an Admin sees and edits their own
 * company's chart (anyone else: 404). Every change goes through OrgChartStore, the same writes as the bot's API, with
 * the version the page loaded: a stale save answers 409 and the page says "Someone else changed the chart. Reload."
 * without clearing what was typed.
 */
class OrgChartPageController extends Controller
{
    /** At most this many people in the picker (bounded read). */
    private const PEOPLE = 2000;

    public function index()
    {
        $co = $this->company();
        [$chart, $version] = OrgChartStore::read($co);

        return view('org-chart.index', [
            'company' => Company::name($co),
            'unreadable' => $chart === null,
            'chart' => $chart === null ? null : OrgChartStore::view($chart, $version),
            'people' => $this->people($co),
        ]);
    }

    public function add(Request $request): JsonResponse
    {
        return $this->write(fn (string $co, array $body) => OrgChartStore::add($co, $body), $request);
    }

    public function patch(Request $request, string $box): JsonResponse
    {
        return $this->write(fn (string $co, array $body) => OrgChartStore::patch($co, $box, $body), $request);
    }

    public function remove(Request $request, string $box): JsonResponse
    {
        return $this->write(fn (string $co, array $body) => OrgChartStore::remove($co, $box, $body), $request);
    }

    public function move(Request $request): JsonResponse
    {
        return $this->write(fn (string $co, array $body) => OrgChartStore::move($co, $body), $request);
    }

    /** The signed-in user's company, when they are a CEO or Admin; else 404. */
    private function company(): string
    {
        $user = Auth::user();
        if (!\App\Services\SiteIdentity\IdentitySwitch::enabled()) abort(404); // off: the site as before 379
        if (!AccountRoles::managesChart($user?->employeeProfile?->role) || People::inactive($user?->employeeProfile?->status)) abort(404);

        return Company::ofUser($user);
    }

    private function write(Closure $change, Request $request): JsonResponse
    {
        $co = $this->company();
        try {
            return response()->json(['chart' => $change($co, (array) $request->json()->all())]);
        } catch (IdentityError $e) {
            return $e->render();
        } catch (Throwable $e) {
            \App\Http\Middleware\SiteIdentityGuard::logException('org chart page write failed', $e, 'org-chart');

            return (new IdentityError('unavailable'))->render();
        }
    }

    /** @return array<int, string> id => name, the active people of $co */
    private function people(string $co): array
    {
        $ids = UserCompanies::scope(DB::table('users'), 'users.id', $co)->orderBy('users.id')->limit(self::PEOPLE)->pluck('users.id')->all();
        $out = [];
        foreach (People::rowsOf($ids) as $id => $row) {
            if (!People::inactive($row['profile']?->status)) $out[$id] = People::shape($row)['name'];
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }
}
