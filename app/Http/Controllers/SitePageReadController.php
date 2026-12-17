<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SiteReadGuard;
use App\Models\User;
use App\Services\SiteIdentity\People;
use App\Services\SiteRead\SiteReadResponse;
use App\Services\SiteReads\Pages\PageExport;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadAccess;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Services\SiteReads\Pages\ReadBudget;
use App\Services\SiteReads\Pages\WholeTimeLimit;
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
 * - their role's site menu shows the page (NavAccess::allows on navPath(), else 403 `actor`); a read that implements
 *   PageReadAccess (spec 423) answers this with its own rule instead;
 * - their team pages (spec 389, TeamPages): none left is 403 `actor`; a list narrows the read (`_team_pages`).
 * Then the read, in one time budget (ReadBudget; too_slow) with its caps (too_large, or the table's rows cut with
 * `meta.capped`), answered as {"key","built_at","data","meta":{"rows","capped"}} (no-store, at most 1 MiB).
 */
class SitePageReadController extends Controller
{
    public const MAX_ROWS = 2000;
    public const LIMIT_MS = 4000;
    /** Spec 397: an export's longest time and largest file. */
    public const MAX_EXPORT_MS = 15000;
    public const MAX_EXPORT_BYTES = 16777216;
    /** Spec 398: hyphens (keys of 393 to 395, 397) or underscores (396's keys). */
    public const KEY = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';

    public function show(Request $request, string $key): Response
    {
        $ctx = $request->attributes->get('site_read');
        $class = preg_match(self::KEY, $key) ? (config('site_page_reads')[$key] ?? null) : null;
        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, PageRead::class)) return SiteReadResponse::error('not_found');
        /** @var PageRead $read */
        $read = app($class);
        if ($read->key() !== $key) return SiteReadResponse::error('not_found');
        // Spec 423: a read with its own access rule (PageReadAccess) replaces the role-menu check with it.
        $allows = $read instanceof PageReadAccess ? fn (User $u, string $role) => $read->allowsPerson($u, $role) : null;
        [$refused, $p, $user] = self::person($ctx, $read->rules(), $read->navPath(), 'page', $allows);
        if ($refused !== null) return $refused;

        $maxRows = $read instanceof PageReadLimits ? $read->maxRows() : self::MAX_ROWS;
        $limitMs = $read instanceof PageReadLimits ? $read->limitMs() : self::LIMIT_MS;
        $started = hrtime(true);
        try {
            $data = ReadBudget::run($limitMs, fn () => $read->read($p, $user));
        } catch (PageReadRefused $e) {
            return SiteReadResponse::error($e->reason);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'page');

            return SiteReadResponse::error('unavailable');
        }

        // Spec 398: a read whose limit covers its PHP too (spec 397) is refused when it finished late.
        if ($read instanceof WholeTimeLimit && (hrtime(true) - $started) / 1e6 > $limitMs) return SiteReadResponse::error('too_slow');

        return self::answer($key, $data, $maxRows, defined($read::class . '::ROWS') ? constant($read::class . '::ROWS') : false);
    }

    /**
     * Spec 397 (integration 398): GET /api/gateway/site/reads/export/{key}, a page's file (config/site_page_exports.php),
     * after the same checks as a page read. 409 `empty` when nothing matches; the file is the page's own export, at most
     * MAX_EXPORT_BYTES, sent as an attachment with a plain name of at most 120 characters.
     */
    public function export(Request $request, string $key): Response
    {
        $ctx = $request->attributes->get('site_read');
        $class = preg_match(self::KEY, $key) ? (config('site_page_exports')[$key] ?? null) : null;
        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, PageExport::class)) return SiteReadResponse::error('not_found');
        /** @var PageExport $export */
        $export = app($class);
        if ($export->key() !== $key) return SiteReadResponse::error('not_found');
        [$refused, $p, $user] = self::person($ctx, $export->rules(), $export->navPath(), 'export');
        if ($refused !== null) return $refused;

        $limitMs = min(self::MAX_EXPORT_MS, $export->limitMs());
        $started = hrtime(true);
        try {
            $file = ReadBudget::run($limitMs, fn () => $export->export($p, $user));
        } catch (PageReadRefused $e) {
            return SiteReadResponse::error($e->reason);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'export');

            return SiteReadResponse::error('unavailable');
        }
        if ($export instanceof WholeTimeLimit && (hrtime(true) - $started) / 1e6 > $limitMs) return SiteReadResponse::error('too_slow');
        if ($file === null) return SiteReadResponse::error('empty');
        if (strlen($file['content']) > self::MAX_EXPORT_BYTES) return SiteReadResponse::error('too_large');
        // Plain characters only, at most 120 (the bot's limit), the extension kept.
        $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $file['filename']);
        if (strlen($name) > 120) {
            $ext = strrchr($name, '.');
            $ext = $ext !== false && strlen($ext) <= 8 ? $ext : '';
            $name = substr($name, 0, 120 - strlen($ext)) . $ext;
        }

        return new HttpResponse($file['content'], 200, ['Content-Type' => $file['type'], 'Content-Disposition' => 'attachment; filename=' . $name,
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * The checks before a read or an export, in order: an exact actor pair, `site_user` (digits) and only the rules'
     * parameters (empty = left out), valid; an active person of this company whose role's menu shows $navPath and whose
     * team has pages. [refusal or null, the parameters with `_team_pages`, the person]. $allows (spec 423,
     * PageReadAccess): the read's own rule in place of the role menu.
     *
     * @return array{0: ?Response, 1: array<string, mixed>, 2: ?User}
     */
    private static function person(array $ctx, array $rules, string $navPath, string $route, ?\Closure $allows = null): array
    {
        $p = $ctx['params'];
        if ($ctx['scope'] !== SiteReadGuard::SCOPE_SITE) return [SiteReadResponse::error('actor'), [], null];

        // The person the read is for: required, and an active person of this company.
        $raw = $p['site_user'] ?? null;
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,18}$/D', $raw)) return [SiteReadResponse::error('filters'), [], null];
        unset($p['site_user']);
        if (array_diff(array_keys($p), array_keys($rules)) !== []) return [SiteReadResponse::error('filters'), [], null];
        // An empty value is the parameter left out, as on the pages' forms (rules skip empty values, reads would not).
        $p = array_filter($p, fn ($v) => $v !== '');
        if (Validator::make($p, $rules)->fails()) return [SiteReadResponse::error('filters'), [], null];

        try {
            $co = Company::current();
            $person = People::find($co, $raw);
            if ($person === null || People::inactive($person['profile']?->status)) return [SiteReadResponse::error('actor'), [], null];
            $user = User::find((int) $raw);
            if ($user === null) return [SiteReadResponse::error('actor'), [], null];
            $role = preg_replace('/\s+/u', ' ', trim((string) ($person['profile']?->role ?? $user->role ?? '')));
            if (!($allows !== null ? $allows($user, $role) : NavAccess::allows($role, $navPath))) return [SiteReadResponse::error('actor'), [], null];
            $team = TeamPages::visibleTo((int) $raw, $co);
            if ($team === []) return [SiteReadResponse::error('actor'), [], null];
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, $route);

            return [SiteReadResponse::error('unavailable'), [], null];
        }

        return [null, $p + ['_team_pages' => $team], $user];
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
