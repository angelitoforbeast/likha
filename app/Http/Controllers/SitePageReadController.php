<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SiteReadGuard;
use App\Models\User;
use App\Services\SiteIdentity\People;
use App\Services\SiteRead\SiteReadResponse;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Services\SiteReads\Pages\ReadBudget;
use App\Support\Company;
use App\Support\NavAccess;
use App\Support\OrgChart\TeamPages;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 393 (shared contract): GET /api/gateway/site/reads/page/{key}, one site page read for the bot. SiteReadGuard has
 * already checked the method, limits, switch, body, headers, signature (over the path with this key), nonce, actor and
 * company, and runs this as the read's company. Here, in order, before anything is read:
 * - the key is in config/site_page_reads.php (else 404 `not_found`);
 * - the actor is listed as an exact pair (a "*" actor reads only with a Page list, which a page read has none of: 403);
 * - `site_user` is given (digits, else 422 `filters`) and is an active person of the read's company (else 403 `actor`);
 * - every other parameter is one the read names in rules() and passes them (else 422 `filters`);
 * - their role's site menu shows the page (NavAccess::allows on navPath(), else 403 `actor`);
 * - their team pages (spec 389, TeamPages): none left is 403 `actor`; a list narrows the read (`_team_pages`).
 * Then the read, in one time budget (ReadBudget; too_slow) with its caps (too_large, or the table's rows cut with
 * `meta.capped`), answered as {"key","built_at","data","meta":{"rows","capped"}} (no-store, at most 1 MiB).
 */
class SitePageReadController extends Controller
{
    public const MAX_ROWS = 2000;
    public const LIMIT_MS = 4000;
    /** Spec 398: hyphens (keys of 393 to 395, 397) or underscores (396's keys). */
    public const KEY = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';

    public function show(Request $request, string $key): Response
    {
        $ctx = $request->attributes->get('site_read');
        $p = $ctx['params'];
        $class = preg_match(self::KEY, $key) ? (config('site_page_reads')[$key] ?? null) : null;
        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, PageRead::class)) return SiteReadResponse::error('not_found');
        /** @var PageRead $read */
        $read = app($class);
        if ($read->key() !== $key) return SiteReadResponse::error('not_found');
        if ($ctx['scope'] !== SiteReadGuard::SCOPE_SITE) return SiteReadResponse::error('actor');

        // The person the read is for: required, and an active person of this company.
        $raw = $p['site_user'] ?? null;
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,18}$/D', $raw)) return SiteReadResponse::error('filters');
        unset($p['site_user']);
        $rules = $read->rules();
        if (array_diff(array_keys($p), array_keys($rules)) !== []) return SiteReadResponse::error('filters');
        // An empty value is the parameter left out, as on the pages' forms (rules skip empty values, reads would not).
        $p = array_filter($p, fn ($v) => $v !== '');
        if (Validator::make($p, $rules)->fails()) return SiteReadResponse::error('filters');

        try {
            $co = Company::current();
            $person = People::find($co, $raw);
            if ($person === null || People::inactive($person['profile']?->status)) return SiteReadResponse::error('actor');
            $user = User::find((int) $raw);
            if ($user === null) return SiteReadResponse::error('actor');
            $role = preg_replace('/\s+/u', ' ', trim((string) ($person['profile']?->role ?? $user->role ?? '')));
            if (!NavAccess::allows($role, $read->navPath())) return SiteReadResponse::error('actor');
            $team = TeamPages::visibleTo((int) $raw, $co);
            if ($team === []) return SiteReadResponse::error('actor');
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'page');

            return SiteReadResponse::error('unavailable');
        }

        $maxRows = $read instanceof PageReadLimits ? $read->maxRows() : self::MAX_ROWS;
        $limitMs = $read instanceof PageReadLimits ? $read->limitMs() : self::LIMIT_MS;
        try {
            $data = ReadBudget::run($limitMs, fn () => $read->read($p + ['_team_pages' => $team], $user));
        } catch (PageReadRefused $e) {
            return SiteReadResponse::error($e->reason);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'page');

            return SiteReadResponse::error('unavailable');
        }

        return self::answer($key, $data, $maxRows, defined($read::class . '::ROWS') ? constant($read::class . '::ROWS') : false);
    }

    /**
     * The envelope; the table is data.rows (address search: data.results), cut at $maxRows. Spec 398: a read that names
     * its table with a ROWS class constant (spec 395: a data key, or null for none) is counted on that key; a read whose
     * data._status is 202 (spec 395: the page is still calculating days) is answered 202.
     */
    public static function answer(string $key, array $data, int $maxRows, string|false|null $rowsKey = false): Response
    {
        $status = ($data['_status'] ?? null) === 202 ? 202 : 200;
        // Spec 398: a read that counts its own rows (spec 396: nested lists) sends the count as data._rows.
        $ownRows = isset($data['_rows']) && is_int($data['_rows']) ? max(0, $data['_rows']) : null;
        $ownCapped = ($data['_capped'] ?? null) === true;
        unset($data['_status'], $data['_rows'], $data['_capped']);
        $list = $rowsKey !== false ? ($rowsKey !== null && array_key_exists($rowsKey, $data) ? $rowsKey : null)
            : (array_key_exists('rows', $data) ? 'rows' : (array_key_exists('results', $data) ? 'results' : null));
        $capped = false;
        if ($list !== null && is_array($data[$list]) && count($data[$list]) > $maxRows) {
            $data[$list] = array_slice($data[$list], 0, $maxRows);
            $capped = true;
        }
        // Spec 398: a read that stops on its own source cap (394's idle summary) says so in data.capped.
        if (($data['capped'] ?? null) === true || $ownCapped) $capped = true;
        $rows = $ownRows ?? ($list !== null && is_array($data[$list]) ? count($data[$list]) : 0);
        try {
            $json = json_encode(['key' => $key, 'built_at' => now('Asia/Manila')->format('Y-m-d\TH:i:sP'), 'data' => $data,
                'meta' => ['rows' => $rows, 'capped' => $capped]], SiteReadResponse::FLAGS | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException) {
            return SiteReadResponse::error('unavailable');
        }
        if (strlen($json) > SiteReadResponse::MAX_BYTES) return SiteReadResponse::error('too_large');

        return new HttpResponse($json, $status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }
}
