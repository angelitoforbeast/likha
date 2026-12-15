<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SiteReadGuard;
use App\Models\User;
use App\Services\SiteIdentity\People;
use App\Services\SiteRead\SiteReadResponse;
use App\Services\SiteReads\Pages\PageExport;
use App\Services\SiteReads\Pages\PageRead;
use App\Services\SiteReads\Pages\PageReadLimits;
use App\Services\SiteReads\Pages\PageReadRefused;
use App\Services\SiteReads\Pages\ReadBudget;
use App\Support\Company;
use App\Support\NavAccess;
use App\Support\OrgChart\TeamPages;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * The shared contract's generic page read (GET /api/gateway/site/reads/page/{key}) and spec 397's export
 * (GET /api/gateway/site/reads/export/{key}). SiteReadGuard has checked the signature, nonce, actor, limits and company
 * (the read runs as it). Here, before anything is read: the key (404 not_found), the parameters (only the key's own and
 * `site_user`, each by its rules: 422 filters), the signed site user (an active person of the read's company), their
 * role's site menu (NavAccess on the key's navPath) and their team (389): any of those 403 actor. Then the read, inside
 * its time limit (503 too_slow) and row cap (`meta.capped`), as that person.
 */
class SitePageReadController extends Controller
{
    /** No key's limit goes past this. */
    public const MAX_MS = 15000;

    /** The largest export file sent. */
    public const MAX_EXPORT_BYTES = 16777216;

    public function show(Request $request, string $key): Response
    {
        $read = self::registered('site_page_reads', $key, PageRead::class);
        if ($read === null) return SiteReadResponse::error('not_found');
        [$refusal, $params, $user] = self::check($request, $read->rules(), $read->navPath());
        if ($refusal !== null) return SiteReadResponse::error($refusal);
        $limits = $read instanceof PageReadLimits ? $read : null;
        $ms = min(self::MAX_MS, $limits?->limitMs() ?? PageReadLimits::MS);
        $max = $limits?->maxRows() ?? PageReadLimits::ROWS;

        try {
            $data = ReadBudget::run($ms, fn () => $read->read($params, $user));
        } catch (PageReadRefused $e) {
            return SiteReadResponse::error($e->reason);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'page:' . $key);

            return SiteReadResponse::error('unavailable');
        }

        $rows = is_array($data['rows'] ?? null) ? count($data['rows']) : 0;
        $capped = $rows > $max;
        if ($capped) $data['rows'] = array_slice($data['rows'], 0, $max);

        return self::answer($key, $data, $rows, $capped);
    }

    public function export(Request $request, string $key): \Symfony\Component\HttpFoundation\Response
    {
        $export = self::registered('site_page_exports', $key, PageExport::class);
        if ($export === null) return SiteReadResponse::error('not_found');
        [$refusal, $params, $user] = self::check($request, $export->rules(), $export->navPath());
        if ($refusal !== null) return SiteReadResponse::error($refusal);

        try {
            $file = ReadBudget::run(min(self::MAX_MS, $export->limitMs()), fn () => $export->export($params, $user));
        } catch (PageReadRefused $e) {
            return SiteReadResponse::error($e->reason);
        } catch (Throwable $e) {
            SiteReadGuard::logException('site read failed', $e, 'export:' . $key);

            return SiteReadResponse::error('unavailable');
        }
        if ($file === null) return SiteReadResponse::error('empty');
        if (strlen($file['content']) > self::MAX_EXPORT_BYTES) return SiteReadResponse::error('too_large');
        // Plain characters only, at most 120 (the bot's limit), the extension kept.
        $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $file['filename']);
        if (strlen($name) > 120) {
            $ext = strrchr($name, '.');
            $ext = $ext !== false && strlen($ext) <= 8 ? $ext : '';
            $name = substr($name, 0, 120 - strlen($ext)) . $ext;
        }

        return new Response($file['content'], 200, ['Content-Type' => $file['type'], 'Content-Disposition' => 'attachment; filename=' . $name,
            'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** The registered class of $key, or null (unknown key, or a class of the wrong kind). */
    private static function registered(string $config, string $key, string $interface): ?object
    {
        $class = config($config . '.' . $key);
        if (!is_string($class) || !class_exists($class)) return null;
        $object = app($class);

        return $object instanceof $interface && $object->key() === $key ? $object : null;
    }

    /**
     * The checks before a read: [refusal code or null, the parameters for the read (with `_team_pages`), the site user].
     *
     * @return array{0: ?string, 1: array<string, mixed>, 2: ?User}
     */
    private static function check(Request $request, array $rules, string $navPath): array
    {
        $ctx = $request->attributes->get('site_read');
        // A "*" actor reads only with a Page list (spec 360), which a page read has none of.
        if (($ctx['scope'] ?? null) !== SiteReadGuard::SCOPE_SITE) return ['actor', [], null];
        $p = $ctx['params'] ?? [];
        $raw = $p['site_user'] ?? null;
        if (!is_string($raw) || !preg_match('/^[1-9][0-9]{0,18}$/D', $raw)) return ['filters', [], null];
        unset($p['site_user']);
        if (array_diff(array_keys($p), array_keys($rules)) !== []) return ['filters', [], null];
        if (Validator::make($p, $rules)->fails()) return ['filters', [], null];

        $co = Company::current();
        $person = People::find($co, $raw);
        if ($person === null || People::inactive($person['profile']?->status)) return ['actor', [], null];
        if (!NavAccess::allows($person['profile']?->role, $navPath)) return ['actor', [], null];
        $team = TeamPages::visibleTo((int) $raw, $co);
        if ($team === []) return ['actor', [], null];
        $user = User::find((int) $raw);
        if ($user === null) return ['actor', [], null];

        return [null, $p + ['_team_pages' => $team], $user];
    }

    /** {"key","built_at","data","meta":{"rows","capped"}}; over 1 MiB 503 too_large. */
    private static function answer(string $key, array $data, int $rows, bool $capped): Response
    {
        try {
            $json = json_encode(['key' => $key, 'built_at' => now('Asia/Manila')->format('Y-m-d\TH:i:sP'), 'data' => $data,
                'meta' => ['rows' => $rows, 'capped' => $capped]], SiteReadResponse::FLAGS | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException) {
            return SiteReadResponse::error('unavailable');
        }
        if (strlen($json) > SiteReadResponse::MAX_BYTES) return SiteReadResponse::error('too_large');

        return new Response($json, 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }
}
