<?php

namespace Tests\Feature\SiteReads\Shipping397;

use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../../Company/368b/D/JntCompanyTestCase.php';
require_once __DIR__ . '/ShippingFixture.php';

/**
 * Spec 397 S-397.1: the four shipping pages answer exactly as before the move of their work into services. The
 * fixtures were recorded from the base (aad91c4c) with PIN_397_RECORD=1 on the same made-up rows.
 */
class ShippingPagePinTest extends JntCompanyTestCase
{
    use ShippingFixture;

    private const PAGES = [
        'rts-default' => ['/jnt_rts', ['results', 'from', 'to', 'full', 'projection', 'itemOptions', 'rangeNotice']],
        'rts-range' => ['/jnt_rts?from=2026-10-01&to=2026-12-10', ['results', 'from', 'to', 'full', 'projection', 'itemOptions', 'rangeNotice']],
        'rts-too-long' => ['/jnt_rts?from=2026-01-01&to=2026-12-10', ['results', 'from', 'to', 'rangeNotice']],
        'hold-item-name-pivot' => ['/jnt/hold?q=&date_range=2026-11-01+to+2026-12-10&group=item_name&per_date=1&lookback_days=3&as_of_date=2026-12-10', null],
        'hold-item-units-pivot' => ['/jnt/hold?q=&date_range=2026-11-01+to+2026-12-10&group=item&per_date=1&lookback_days=5&as_of_date=2026-12-10', null],
        'hold-page-list' => ['/jnt/hold?q=&date_range=2026-11-01+to+2026-12-10&group=page&per_date=0&lookback_days=3&as_of_date=2026-12-09', null],
        'hold-search-blank' => ['/jnt/hold?q=soap&date_range=2026-11-01+to+2026-12-10&group=item_name&per_date=0&lookback_days=7&as_of_date=2026-12-10&include_blank=1', null],
        'hold-download' => ['/jnt/hold/download?date_range=2026-11-01+to+2026-12-10', ['records', 'pages', 'totalHolds', 'rangeSta', 'rangeEnd', 'q', 'page']],
        'hold-download-filtered' => ['/jnt/hold/download?date_range=2026-11-01+to+2026-12-10&PAGE=Shop+L2&q=fan', ['records', 'pages', 'totalHolds', 'rangeSta', 'rangeEnd', 'q', 'page']],
        'supply-default' => ['/jnt/supply', null],
        'supply-filters' => ['/jnt/supply?q=soap&velocity_days=14&running_threshold=0.2&as_of_date=2026-12-09&recent_days=7&profit_filter=', null],
    ];

    private function check(string $name, array $actual): void
    {
        $file = __DIR__ . '/fixtures/' . $name . '.json';
        $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
        if (getenv('PIN_397_RECORD') === '1') {
            file_put_contents($file, $json);
            $this->addToAssertionCount(1);

            return;
        }
        $this->assertFileExists($file);
        $this->assertSame(file_get_contents($file), $json, $name);
    }

    /** @return array<string, array{0: string}> */
    public static function pages(): array
    {
        return array_combine(array_keys(self::PAGES), array_map(fn ($k) => [$k], array_keys(self::PAGES)));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_S_397_1_the_page_answers_as_before(string $name): void
    {
        $this->freezeNow();
        $this->seedShipping();
        $this->signIn('likha');
        [$url, $keys] = self::PAGES[$name];
        $r = $this->get($url)->assertOk();
        $data = $r->original->getData();
        unset($data['__env'], $data['app'], $data['errors'], $data['attributes'], $data['slot'], $data['componentName']);
        // Spec 408: the supply page also says when its copy of the closed days' item dates was built (not in the base).
        if (str_starts_with($name, 'supply-')) {
            $this->assertSame('2026-12-10 12:00', $data['itemDatesBuiltAt']);
            unset($data['itemDatesBuiltAt']);
        }
        if ($keys !== null) $data = array_intersect_key($data, array_flip($keys));
        ksort($data);
        $this->check($name, self::plain($data));
    }

    public function test_S_397_2_the_hold_export_file_is_as_before(): void
    {
        $this->freezeNow();
        $this->seedShipping();
        $this->signIn('likha');
        foreach (['export-all' => '/jnt/hold/export?date_range=2026-11-01+to+2026-12-10',
                  'export-page' => '/jnt/hold/export?date_range=2026-11-01+to+2026-12-10&PAGE=Shop+L&q=soap'] as $name => $url) {
            $r = $this->get($url)->assertOk();
            $this->check($name, ['disposition' => $r->headers->get('Content-Disposition'), 'type' => $r->headers->get('Content-Type'),
                'body' => explode("\n", $r->getContent())]);
        }
        // Nothing matches: the page goes back with its message.
        $this->get('/jnt/hold/export?date_range=2026-01-01+to+2026-01-02')->assertRedirect()->assertSessionHas('error', 'No HOLD orders found for the selected filters.');
    }
}
