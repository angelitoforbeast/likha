<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SiteReadGuard;
use App\Models\User;
use App\Services\SiteIdentity\People;
use App\Services\SiteRead\ReplyRows;
use App\Services\SiteRead\SiteReadResponse;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Support\Company;
use App\Support\NavAccess;
use App\Support\OrgChart\TeamPages;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Shared contract: GET /api/gateway/site/reads/page/{key}, one site page's data for the bot's own screens.
 * SiteReadGuard has already checked the method, limits, switch, body, headers, signature, nonce, actor and company.
 * Here, in order, before the page's code runs:
 *   1. the key is registered (config/site_page_reads.php), else 404 `not_enabled`;
 *   2. the signed `site_user` is there (else 422 `filters`) and is an active person of the read's company (else 403
 *      `actor`);
 *   3. their site role may open the page: NavAccess for the key's navPath() (the menu's own rule), else 403 `actor`;
 *   4. the parameters are exactly the key's (rules()), else 422 `filters`;
 *   5. the 389 team scope: a person whose teams give them no page reads nothing (403 `actor`); otherwise their page
 *      keys (or null for every page) go to the read as `_team_pages`, and the read keeps only those pages' rows.
 * Then the read runs under the key's time limit (LIMIT_MS: every plain SELECT of the session is stopped at that limit
 * by MySQL, and a read that took longer in all is refused `too_slow`, never sent) and row cap (ROW_CAP on the list in
 * data[ROWS]: more rows are cut to the cap and meta.capped says so). MySQL's limit does not stop a statement that
 * writes, such as a CREATE TEMPORARY TABLE ... AS SELECT: a key whose page builds one (the Daily Summary) is bounded by
 * its own short range (MAX_DAYS) instead, and its answer is still refused when late.
 */
class SitePageReadController extends Controller
{
    public const DEFAULT_LIMIT_MS = 4000;
    public const MAX_LIMIT_MS = 15000;
    public const DEFAULT_ROW_CAP = 2000;

    /** @var (Closure(): float)|null milliseconds since an arbitrary start; tests replace the clock */
    public static ?Closure $clock = null;

    public function show(Request $request, string $key): Response
    {
        $ctx = $request->attributes->get('site_read');
        $p = $ctx['params'];

        $read = self::reader($key);
        if ($read === null) return SiteReadResponse::error('not_enabled');
        // A "*" actor (spec 360) reads only with a Page list; a page read has none, so only an exact pair may page-read.
        if ($ctx['scope'] !== SiteReadGuard::SCOPE_SITE) return SiteReadResponse::error('actor');

        // 2. The person.
        $raw = $p['site_user'] ?? null;
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,18}$/D', $raw)) return SiteReadResponse::error('filters');
        $co = Company::current();
        $person = People::find($co, $raw);
        if ($person === null || People::inactive($person['profile']?->status)) return SiteReadResponse::error('actor');
        $user = User::find((int) $raw);
        if ($user === null || Company::ofUser($user) !== $co) return SiteReadResponse::error('actor');

        // 3. The menu's own rule for the page.
        if (!NavAccess::allows($person['profile']?->role, $read->navPath())) return SiteReadResponse::error('actor');

        // 4. Exactly the key's parameters.
        unset($p['site_user']);
        $rules = $read->rules();
        if (array_diff(array_keys($p), array_keys($rules)) !== []) return SiteReadResponse::error('filters');
        $v = Validator::make($p, $rules);
        if ($v->fails()) return SiteReadResponse::error('filters');
        $params = $v->validated();

        // 5. The team scope (spec 389): only ever narrows.
        $team = TeamPages::visibleTo((int) $raw, $co);
        if ($team === []) return SiteReadResponse::error('actor');
        $params['_team_pages'] = $team === null ? null : array_values(array_map(fn ($n) => Company::pageKey($n), $team));

        $class = $read::class;
        $limit = min(self::MAX_LIMIT_MS, max(1, defined($class . '::LIMIT_MS') ? (int) constant($class . '::LIMIT_MS') : self::DEFAULT_LIMIT_MS));
        $cap = defined($class . '::ROW_CAP') ? (int) constant($class . '::ROW_CAP') : self::DEFAULT_ROW_CAP;
        $rowsKey = defined($class . '::ROWS') ? constant($class . '::ROWS') : 'rows';

        $now = self::$clock ?? fn (): float => hrtime(true) / 1e6;
        $started = $now();
        try {
            $data = self::limited($limit, fn () => $read->read($params, $user));
        } catch (PageReadRefused $e) {
            return SiteReadResponse::error($e->reason);
        } catch (QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), ReplyRows::TIMEOUT_CODES, true)) return SiteReadResponse::error('too_slow');
            SiteReadGuard::logException('site page read failed', $e, 'page:' . $key);

            return SiteReadResponse::error('unavailable');
        } catch (Throwable $e) {
            SiteReadGuard::logException('site page read failed', $e, 'page:' . $key);

            return SiteReadResponse::error('unavailable');
        }
        if ($now() - $started > $limit) return SiteReadResponse::error('too_slow');

        $status = 200;
        if (($data['_status'] ?? null) === 202) $status = 202;
        unset($data['_status']);

        $rows = 0;
        $capped = false;
        if (is_string($rowsKey) && isset($data[$rowsKey]) && is_array($data[$rowsKey]) && array_is_list($data[$rowsKey])) {
            $rows = count($data[$rowsKey]);
            if ($rows > $cap) {
                $data[$rowsKey] = array_slice($data[$rowsKey], 0, $cap);
                $rows = $cap;
                $capped = true;
            }
        }

        return SiteReadResponse::ok($ctx['site'], [
            'key' => $key,
            'built_at' => now('Asia/Manila')->format('Y-m-d\TH:i:sP'),
            'data' => $data,
            'meta' => ['rows' => $rows, 'capped' => $capped],
        ], $status);
    }

    /** The registered read of $key, or null. */
    public static function reader(string $key): ?PageRead
    {
        $class = config('site_page_reads')[$key] ?? null;
        if (!is_string($class) || !class_exists($class)) return null;
        $read = app($class);

        return $read instanceof PageRead && $read->key() === $key ? $read : null;
    }

    /**
     * Runs $read with every SELECT of this connection stopped at $ms (MySQL max_execution_time, MariaDB
     * max_statement_time, Postgres statement_timeout), then puts the session's own value back. sqlite has no such
     * limit; there the total time check above is the limit.
     */
    private static function limited(int $ms, Closure $read): mixed
    {
        $db = DB::connection();
        $driver = $db->getDriverName();
        [$set, $reset] = [null, null];
        try {
            if ($driver === 'mysql' || $driver === 'mariadb') {
                $maria = $driver === 'mariadb' || str_contains(strtolower((string) $db->selectOne('SELECT VERSION() AS v')->v), 'mariadb');
                $var = $maria ? 'max_statement_time' : 'max_execution_time';
                $before = $db->selectOne("SELECT @@SESSION.$var AS v")->v;
                $set = "SET SESSION $var = " . ($maria ? number_format($ms / 1000, 3, '.', '') : (int) $ms);
                $reset = "SET SESSION $var = " . ($maria ? number_format((float) $before, 3, '.', '') : (int) $before);
            } elseif ($driver === 'pgsql') {
                $set = 'SET statement_timeout = ' . (int) $ms;
                $reset = 'RESET statement_timeout';
            }
            if ($set !== null) $db->statement($set);

            return $read();
        } finally {
            if ($reset !== null) {
                try {
                    $db->statement($reset);
                } catch (Throwable) {
                }
            }
        }
    }
}
