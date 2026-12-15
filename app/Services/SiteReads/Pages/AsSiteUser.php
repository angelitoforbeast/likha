<?php

namespace App\Services\SiteReads\Pages;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Spec 395: runs a site page's own read code as the signed site user, on a GET request of its own (the page's path and
 * query), exactly as the page's browser call would run it: Auth::user() is that person, request() is that request.
 * The signed API request and its user (none) are put back afterwards, whatever happens. Nothing is written to a
 * session: the read API has none, and the user is set on the guard in memory only.
 *
 * The page code's own refusals (abort(404) / abort(403) for a role it doesn't serve, or another company's page) become
 * PageReadRefused `actor`; any other HTTP status the page answers is `unavailable`.
 */
final class AsSiteUser
{
    /**
     * @template T
     * @param  array<string, mixed>  $query
     * @param  Closure(Request): T  $read
     * @return T
     */
    public static function run(User $user, string $path, array $query, Closure $read): mixed
    {
        $app = app();
        $guard = Auth::guard();
        $before = $guard->hasUser() ? $guard->user() : null;
        $outer = $app['request'];

        $sub = Request::create($path, 'GET', $query, [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $sub->setUserResolver(fn () => $user);
        $app->instance('request', $sub);
        Facade::clearResolvedInstance('request');
        $guard->setUser($user);
        try {
            return $read($sub);
        } catch (HttpExceptionInterface $e) {
            throw new PageReadRefused(self::refusal($e->getStatusCode()));
        } finally {
            $app->instance('request', $outer);
            Facade::clearResolvedInstance('request');
            if ($before !== null) {
                $guard->setUser($before);
            } else {
                $guard->forgetUser();
            }
        }
    }

    /**
     * The JSON a page endpoint answered, as an array; a status other than 200 (and 202 when $accepted) is refused as
     * the page's own refusal.
     *
     * @return array{0: int, 1: array}
     */
    public static function json(Response $response, bool $accepted = false): array
    {
        $status = $response->getStatusCode();
        if ($status !== 200 && !($accepted && $status === 202)) throw new PageReadRefused(self::refusal($status));
        $data = json_decode((string) $response->getContent(), true);
        if (!is_array($data)) throw new PageReadRefused('unavailable');

        return [$status, $data];
    }

    private static function refusal(int $status): string
    {
        // 422 inside a page read is the page's own setup refusal (e.g. no fee settings for the date): the parameters were
        // already checked against the key's rules, so it is not the caller's input.
        return match ($status) {
            403, 404 => 'actor',
            default => 'unavailable',
        };
    }
}
