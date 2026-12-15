<?php

namespace Tests\Feature\SiteRead\Pages;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Spec 396 S-396.1 "site page answers unchanged": every answer of the three site pages for the made-up data, byte for
 * byte, as the base code (aad91c4c) gave it before their queries moved into services. The golden copies in pins/ were
 * written on the base code (PIN_WRITE=1) and are never rewritten by this work.
 */
class MarketingPagesPinTest extends MarketingPagesTestCase
{
    public static function answers(): array
    {
        return [
            'daily output today' => ['daily-output-today.html', '/ads_manager/daily-output', false],
            'daily output Dec 4' => ['daily-output-dec4.html', '/ads_manager/daily-output?day=2026-12-04', false],
            'timeline buckets' => ['timeline-data.json', '/ads_manager/cpp/timeline/data', true],
            'timeline buckets, clock, range' => ['timeline-data-clock.json', '/ads_manager/cpp/timeline/data?start=2026-12-01&end=2026-12-05&cutoff_mode=clock', true],
            'timeline hourly today' => ['timeline-hourly-dec5.json', '/ads_manager/cpp/timeline/hourly?date=2026-12-05', true],
            'timeline hourly Dec 4' => ['timeline-hourly-dec4.json', '/ads_manager/cpp/timeline/hourly?date=2026-12-04', true],
            'timeline hourly totals' => ['timeline-totals.json', '/ads_manager/cpp/timeline/hourly-totals', true],
            'timeline hourly totals, range' => ['timeline-totals-range.json', '/ads_manager/cpp/timeline/hourly-totals?start=2026-11-20&end=2026-12-04', true],
            'retrieve range' => ['retrieve-range.html', '/pancake/retrieve2?date_from=2026-12-04&date_to=2026-12-05', false],
            'retrieve last 7, page contains' => ['retrieve-last7.html', '/pancake/retrieve2?preset=last7&page_contains=shop', false],
            'retrieve export range' => ['retrieve-export-range.json', '/pancake/retrieve2/export?date_from=2026-12-04&date_to=2026-12-05', true],
            'retrieve export yesterday' => ['retrieve-export-yesterday.json', '/pancake/retrieve2/export', true],
        ];
    }

    #[DataProvider('answers')]
    public function test_S_396_1_the_site_page_answers_exactly_as_before(string $file, string $uri, bool $json): void
    {
        $response = $json ? $this->webJson($uri) : $this->web($uri);
        $response->assertOk();
        $body = self::stable((string) $response->getContent());
        $path = __DIR__ . '/pins/' . $file;

        if (getenv('PIN_WRITE') === '1') {
            @mkdir(dirname($path), 0777, true);
            file_put_contents($path, $body);
            $this->markTestSkipped('pin written');
        }

        $this->assertFileExists($path);
        $this->assertSame(file_get_contents($path), $body, $file . ' changed');
    }

    /** Only what changes on every request (the CSRF token) is masked. */
    private static function stable(string $body): string
    {
        $body = preg_replace('/(name="csrf-token" content=")[^"]*"/', '$1TOKEN"', $body);

        return preg_replace('/(name="_token" value=")[^"]*"/', '$1TOKEN"', $body);
    }
}
