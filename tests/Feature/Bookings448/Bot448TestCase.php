<?php

namespace Tests\Feature\Bookings448;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Bookings446\Views446TestCase;

require_once __DIR__ . '/../Bookings446/Views446TestCase.php';

/**
 * Spec 448 tests: the 446 views base (now Tuesday 2026-12-15 10:00 Manila; Luna Dental, a Likha page, with Cleaning 45
 * min, Filling 30 min asking a required "Preferred branch", Dr. Sofia Reyes and Dr. Carlo Lim, Mon-Fri 9:00-12:00 and
 * 13:00-17:00; the CEO of Likha) plus the bot's signed identity calls under /api/gateway/site/identity/bookings and the
 * side-by-side check against the site's own web endpoint.
 */
abstract class Bot448TestCase extends Views446TestCase
{
    /** A signed identity call as the bot makes it ($path after /bookings; the query canonical, as the bot signs it). */
    protected function bot(string $method, string $path, User $actor, ?array $body = null): TestResponse
    {
        if (str_contains($path, '?')) {
            [$p, $q] = explode('?', $path, 2);
            $path = $p . '?' . \App\Services\SiteRead\SiteReadSigning::canonical($q)[0];
        }

        return $this->api($method, 'bookings' . $path, $body, $actor);
    }

    /** GET $web (the site's JSON endpoint) and $api (the bot's) for $as: the same status and the same JSON. */
    protected function sameRead(string $web, string $api, array $q, ?User $as = null): TestResponse
    {
        $as ??= $this->ceo;
        $query = http_build_query($q, '', '&', PHP_QUERY_RFC3986);
        $w = $this->actingAs($as)->getJson($web . '?' . $query);
        $b = $this->bot('GET', $api . '?' . $query, $as);
        $this->assertSame($w->status(), $b->status(), $api . ' status: ' . $b->getContent());
        $this->assertSame($w->json(), $b->json(), $api . ' answers what ' . $web . ' answers');

        return $b;
    }

    /** The data the site's web screen got for its view (bookings.raw), as JSON would carry it. */
    protected static function viewData(TestResponse $web): array
    {
        return json_decode(json_encode($web->original->getData(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true);
    }
}
