<?php

namespace Tests\Feature\SiteRead;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** Spec 354, case 354.3: the 60 s clock window, one-time nonces (also two at the same moment), and a failing cache. */
class SiteReadReplayTest extends SiteReadTestCase
{
    use RunsRaceChildren;

    #[DataProvider('sites')]
    public function test_354_3_sixty_seconds_off_passes_and_sixty_one_fails_both_ways(string $site): void
    {
        $this->onSite($site);
        $now = now()->getTimestamp();
        $this->read('nav', '', ['ts' => $now - 60])->assertOk();
        $this->read('nav', '', ['ts' => $now + 60])->assertOk();
        $this->assertError($this->read('nav', '', ['ts' => $now - 61]), 401, 'refused');
        $this->assertError($this->read('nav', '', ['ts' => $now + 61]), 401, 'refused');
    }

    #[DataProvider('sites')]
    public function test_354_3_the_same_request_twice_gets_one_success_and_one_refusal(string $site): void
    {
        $this->onSite($site);
        $h = $this->signedHeaders('nav');
        $this->send('GET', '/api/gateway/site/reads/nav', $h)->assertOk();
        $this->assertError($this->send('GET', '/api/gateway/site/reads/nav', $h), 401, 'refused');
        // A retry with a new timestamp and nonce passes.
        $this->travel(1)->seconds();
        $this->read('nav')->assertOk();
        // The nonce is kept 180 s, keyed by site, gateway and nonce.
        $this->assertContains('site-read:nonce:v1:' . $site . ':forbeast:' . $h['X-Site-Read-Nonce'], RecordingStore::$written);
    }

    public function test_354_3_the_same_request_sent_at_the_same_moment_by_two_processes_succeeds_once(): void
    {
        $this->raceSetup('forbeast:42');
        foreach ([1, 2] as $round) {
            $h = $this->signedHeaders('nav', '', ['ts' => time()]);
            $req = ['uri' => '/api/gateway/site/reads/nav', 'headers' => $h];
            $codes = array_merge(...$this->race('requests', array_fill(0, 4, ['requests' => [$req]])));
            sort($codes);
            $this->assertSame([200, 401, 401, 401], $codes, "round $round");
        }
    }

    #[DataProvider('sites')]
    public function test_354_3_a_failing_cache_reads_nothing(string $site): void
    {
        $this->onSite($site);
        $this->reply();
        DB::enableQueryLog();
        $failing = new class extends \Illuminate\Cache\ArrayStore {
            public function put($key, $value, $seconds)
            {
                if (str_starts_with($key, 'site-read:nonce:')) throw new \RuntimeException('cache down');

                return parent::put($key, $value, $seconds);
            }
        };
        Cache::extend('failing', fn () => Cache::repository($failing));
        config(['cache.stores.failing' => ['driver' => 'failing'], 'cache.default' => 'failing', 'cache.limiter' => 'failing']);
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');
        $this->app->forgetInstance(\Illuminate\Cache\RateLimiter::class);
        Cache::clearResolvedInstances();
        Cache::extend('failing', fn () => Cache::repository($failing));
        DB::flushQueryLog();
        $this->assertError($this->read('replies', 'date=2026-12-05'), 503, 'unavailable');
        $this->assertSame([], array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'chatbot_replies')));
    }
}
