<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SiteReadGuard;
use App\Services\SiteRead\CppRead;
use App\Services\SiteRead\CppReadRefused;
use App\Services\SiteRead\NavRead;
use App\Services\SiteRead\PageList;
use App\Services\SiteRead\ReplyCursor;
use App\Services\SiteRead\ReplyRows;
use App\Services\SiteRead\ReplyRowsTooSlow;
use App\Services\SiteRead\ResultsRead;
use App\Services\SiteRead\ResultsUnavailable;
use App\Services\SiteRead\SiteReadResponse;
use App\Services\SiteRead\SiteReadSigning;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Services\SiteReads\Pages\QueryBudget;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 357: the signed reads (GET /api/gateway/site/reads/{replies,results,nav}; spec 388 adds cpp). SiteReadGuard has already
 * checked the method, limits, on switch, body, headers, signature, nonce and actor. Here: the parameters (only from the
 * canonical query, never Laravel's parsed one), then the read. Invalid input answers 422 before anything is read.
 */
class SiteReadController extends Controller
{
    public function replies(Request $request, ReplyRows $rows): Response
    {
        $ctx = $request->attributes->get('site_read');
        $p = $ctx['params'];
        if (array_diff(array_keys($p), ['date', 'status', 'cursor', 'pages', 'site_user']) !== [] || !self::pastDate($p['date'] ?? null)) return SiteReadResponse::error('filters');
        $status = $p['status'] ?? null;
        if ($status !== null && !in_array($status, ['sent', 'failed', 'skipped'], true)) return SiteReadResponse::error('filters');
        [$ok, $pages] = self::pages($ctx, $p);
        if (!$ok) return SiteReadResponse::error('filters');
        // Spec 389: a signed site user in a team reads only their team's Pages.
        [$refusal, $pages] = self::teamScope($p, $pages);
        if ($refusal !== null) return SiteReadResponse::error($refusal);
        // The cursor is bound to the list too (spec 360): one from another list, or from none, is refused.
        $scope = ['site' => $ctx['site'], 'gateway' => $ctx['gateway'], 'actor' => $ctx['actor'], 'date' => $p['date'], 'status' => $status ?? '',
            'pages' => $pages === null ? '' : PageList::hash($pages)];
        $cursorKey = SiteReadSigning::cursorKey($ctx['key']);
        $window = null;
        if (array_key_exists('cursor', $p)) {
            $window = ReplyCursor::open($cursorKey, $p['cursor'], $scope);
            if ($window === null) return SiteReadResponse::error('filters');
        }

        try {
            $found = $rows->fetch($p['date'], $status, $window[0] ?? null, $window[1] ?? null, $pages);
            $page = array_slice($found, 0, ReplyRows::PER_PAGE);
            $names = $page ? ReplyRows::pageNames() : [];
            $out = array_map(fn ($r) => ReplyRows::row($r, $names), $page);
        } catch (ReplyRowsTooSlow) {
            return SiteReadResponse::error('too_slow');
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'replies');

            return SiteReadResponse::error('unavailable');
        }
        $next = null;
        if (count($found) > ReplyRows::PER_PAGE) {
            // The first page's top id bounds every later page, so rows added while paging never appear.
            $next = ReplyCursor::make($cursorKey, $scope, $window[0] ?? (int) $page[0]->id, (int) $page[ReplyRows::PER_PAGE - 1]->id);
        }

        return SiteReadResponse::ok($ctx['site'], ['rows' => $out, 'next' => $next]);
    }

    public function results(Request $request, ResultsRead $results): Response
    {
        $ctx = $request->attributes->get('site_read');
        $p = $ctx['params'];
        if (array_diff(array_keys($p), ['from', 'to', 'pages', 'site_user']) !== [] || isset($p['from']) !== isset($p['to'])) return SiteReadResponse::error('filters');
        $in = [];
        if (isset($p['from'])) {
            // ChatbotResults::filters() clamps and swaps dates, so every refusal is decided here, before it is called.
            if (!self::pastDate($p['from']) || !self::pastDate($p['to']) || $p['from'] > $p['to']) return SiteReadResponse::error('filters');
            $days = (int) round(Carbon::parse($p['from'])->diffInDays(Carbon::parse($p['to']))) + 1;
            if ($days < 1 || $days > 92) return SiteReadResponse::error('filters');
            $in = ['from' => $p['from'], 'to' => $p['to']];
        }
        [$ok, $pages] = self::pages($ctx, $p);
        if (!$ok) return SiteReadResponse::error('filters');
        // Spec 389: a signed site user in a team reads only their team's Pages.
        [$refusal, $pages] = self::teamScope($p, $pages);
        if ($refusal !== null) return SiteReadResponse::error($refusal);
        // Spec 360: the list is part of the filter set, so a scoped read has its own key and never sees the whole-site copy.
        if ($pages !== null) $in['page_ids'] = implode(',', $pages);

        try {
            [$status, $data] = $pages !== null ? $results->readScoped($in, $ctx['gateway'] . ':' . $ctx['actor']) : $results->read($in);
        } catch (ResultsUnavailable) {
            return SiteReadResponse::error('unavailable');
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'results');

            return SiteReadResponse::error('unavailable');
        }

        return SiteReadResponse::ok($ctx['site'], $data, $status);
    }

    /**
     * Spec 388: the CPP table (/ads_manager/cpp) of this company, view only. `from` and `to` both or neither (default:
     * the page's last 7 days, today included), 1 to 31 days ending today or earlier; `item`, the page's item filter (an
     * exact item name, 1 to 200 characters, no control characters or surrounding spaces); `pages` and `site_user` (spec
     * 389) as Replies.
     * Anything else is 422 before anything is read.
     */
    public function cpp(Request $request, CppRead $cpp): Response
    {
        $ctx = $request->attributes->get('site_read');
        $p = $ctx['params'];
        if (array_diff(array_keys($p), ['from', 'to', 'pages', 'item', 'site_user']) !== [] || isset($p['from']) !== isset($p['to'])) return SiteReadResponse::error('filters');
        if (isset($p['from'])) {
            if (!self::pastDate($p['from']) || !self::pastDate($p['to']) || $p['from'] > $p['to']) return SiteReadResponse::error('filters');
            $days = (int) round(Carbon::parse($p['from'])->diffInDays(Carbon::parse($p['to']))) + 1;
            if ($days < 1 || $days > CppRead::MAX_DAYS) return SiteReadResponse::error('filters');
            [$from, $to] = [$p['from'], $p['to']];
        } else {
            // The page's own default: the 7 days ending today.
            $to = now('Asia/Manila')->toDateString();
            $from = now('Asia/Manila')->subDays(6)->toDateString();
        }
        $item = null;
        if (array_key_exists('item', $p)) {
            $item = $p['item'];
            if (!is_string($item) || $item === '' || mb_strlen($item) > 200 || preg_match('/\p{Cc}/u', $item) || preg_match('/^\s|\s$/u', $item)) {
                return SiteReadResponse::error('filters');
            }
        }
        [$ok, $pages] = self::pages($ctx, $p);
        if (!$ok) return SiteReadResponse::error('filters');
        // Spec 389: a signed site user in a team reads only their team's Pages.
        [$refusal, $pages] = self::teamScope($p, $pages);
        if ($refusal !== null) return SiteReadResponse::error($refusal);

        try {
            $data = $cpp->read($from, $to, $pages, $item);
        } catch (CppReadRefused $e) {
            return SiteReadResponse::error($e->reason);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'cpp');

            return SiteReadResponse::error('unavailable');
        }

        return SiteReadResponse::ok($ctx['site'], ['from' => $from, 'to' => $to, 'item' => $item] + $data);
    }

    /**
     * The shared contract's page read: GET /api/gateway/site/reads/page/{key}, one site page's data for one person.
     * In this order, all before anything is read: a listed key (else 404 not_found); an exact actor pair (a "*" actor
     * reads only Page lists: 403 actor); the signed `site_user` (required, digits) and only the key's own parameters
     * (422 filters); an active person of the read's company whose role's menu shows the page (NavAccess) and who has
     * pages (389 TeamPages; none: 403 actor); the parameters valid by the key's rules (422 filters). Then the read, in
     * its time budget (QueryBudget): too_slow or too_large, never a partial answer.
     */
    public function page(Request $request, string $key): Response
    {
        $ctx = $request->attributes->get('site_read');
        $class = config('site_page_reads.' . $key);
        if (!is_string($class) || !is_subclass_of($class, PageRead::class)) return SiteReadResponse::error('not_found');
        if ($ctx['scope'] !== SiteReadGuard::SCOPE_SITE) return SiteReadResponse::error('actor');

        /** @var PageRead $read */
        $read = app($class);
        $p = $ctx['params'];
        $rules = $read->rules();
        $raw = $p['site_user'] ?? null;
        unset($p['site_user']);
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,18}$/D', $raw) || array_diff(array_keys($p), array_keys($rules)) !== []) {
            return SiteReadResponse::error('filters');
        }

        try {
            $person = self::pagePerson($raw, $read->navPath());
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'page');

            return SiteReadResponse::error('unavailable');
        }
        if ($person === null) return SiteReadResponse::error('actor');

        $validator = \Illuminate\Support\Facades\Validator::make($p, $rules);
        if ($validator->fails()) return SiteReadResponse::error('filters');

        try {
            $limit = defined($class . '::LIMIT_MS') ? (int) constant($class . '::LIMIT_MS') : QueryBudget::DEFAULT_MS;
            $out = QueryBudget::run($limit, fn () => $read->read($validator->validated(), $person));
        } catch (PageReadRefused $e) {
            return SiteReadResponse::error($e->reason);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'page');

            return SiteReadResponse::error('unavailable');
        }

        return SiteReadResponse::ok($ctx['site'], [
            'key' => $key,
            'built_at' => now('Asia/Manila')->format('Y-m-d\TH:i:sP'),
            'data' => $out['data'],
            'meta' => ['rows' => (int) $out['rows'], 'capped' => (bool) ($out['capped'] ?? false)],
        ]);
    }

    /**
     * The signed site user of a page read when they may read it: an active person of the read's company, whose role's
     * menu shows $navPath, with pages (spec 389: someone in a team with no pages sees none). Null: refused.
     */
    public static function pagePerson(string $raw, string $navPath): ?\App\Models\User
    {
        $co = \App\Support\Company::current();
        $person = \App\Services\SiteIdentity\People::find($co, $raw);
        if ($person === null || \App\Services\SiteIdentity\People::inactive($person['profile']?->status)) return null;
        $user = \App\Models\User::with('employeeProfile')->find((int) $raw);
        if ($user === null) return null;
        $role = preg_replace('/\s+/u', ' ', trim((string) ($user->employeeProfile?->role ?? $user->role ?? '')));
        if (!\App\Support\NavAccess::allows($role, $navPath)) return null;
        if (\App\Support\OrgChart\TeamPages::visibleIds((int) $raw, $co) === []) return null;

        return $user;
    }

    public function nav(Request $request, NavRead $nav): Response
    {
        $ctx = $request->attributes->get('site_read');
        if ($ctx['params'] !== []) return SiteReadResponse::error('filters');
        try {
            $links = $nav->links();
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'nav');

            return SiteReadResponse::error('unavailable');
        }
        if ($links === null) return SiteReadResponse::error('unavailable');

        return SiteReadResponse::ok($ctx['site'], ['links' => $links]);
    }

    /**
     * Spec 360: the `pages` parameter. [true, null] without it (allowed only for an exact pair), [true, ids] for a
     * well-formed list, [false, null] for a malformed list or a "*" actor without one (both 422, before any read).
     * @return array{0: bool, 1: array<int, string>|null}
     */
    private static function pages(array $ctx, array $p): array
    {
        if (!array_key_exists('pages', $p)) return [$ctx['scope'] !== SiteReadGuard::SCOPE_PAGES, null];
        $ids = PageList::parse($p['pages']);

        return [$ids !== null, $ids];
    }

    /**
     * Spec 389: the optional signed `site_user`, the site user id of the person reading (the actor is the bot's own user
     * id, so it can't say who that is). Absent: the read as before. Present: digits only (else 422 `filters`), an active
     * person of the read's company (else 403 `actor`); their team pages (TeamPages, the one helper) narrow the read: the
     * listed Pages that are theirs, or all of theirs when no list was sent (more than PageList::MAX: 422 `filters`, send
     * a list). None left: 403 `actor`. A person who sees every page reads as before. It only ever narrows.
     *
     * @param  array<int, string>|null  $pages
     * @return array{0: ?string, 1: array<int, string>|null} a refusal code, or the list to read (null: no list)
     */
    private static function teamScope(array $p, ?array $pages): array
    {
        if (!array_key_exists('site_user', $p)) return [null, $pages];
        $raw = $p['site_user'];
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,18}$/D', $raw)) return ['filters', null];
        $co = \App\Support\Company::current();
        $person = \App\Services\SiteIdentity\People::find($co, $raw);
        if ($person === null || \App\Services\SiteIdentity\People::inactive($person['profile']?->status)) return ['actor', null];
        $theirs = \App\Support\OrgChart\TeamPages::visibleIds((int) $raw, $co);
        if ($theirs === null) return [null, $pages];
        $list = $pages === null ? $theirs : array_values(array_intersect($pages, $theirs));
        if ($list === []) return ['actor', null];
        if (count($list) > PageList::MAX) return ['filters', null];

        return [null, $list];
    }

    /** A real Y-m-d date, not after today in Manila. */
    private static function pastDate(mixed $d): bool
    {
        if (!is_string($d) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $d, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return false;

        return $d <= now('Asia/Manila')->toDateString();
    }
}
