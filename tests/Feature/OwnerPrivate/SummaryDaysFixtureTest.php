<?php

namespace Tests\Feature\OwnerPrivate;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Writes the spec 326 fixtures (the "old full compute"): run on the code before spec 326 (3e244072) with
 * OWNER_PRIVATE_326_FIXTURES=write. Every payload is a refresh=1 item-summary on the seeded dataset, so it is the
 * full compute of that code. Without the variable it only checks that the fixture is there.
 */
class SummaryDaysFixtureTest extends SummaryDaysTestCase
{
    /** Fixture name => [scenario to apply after the seed, minutes to move the clock, role, query]. */
    public static function plan(): array
    {
        $out = [];
        foreach (self::views() as $name => [$role, $query]) $out[$name] = [$name, null, 0, $role, $query];
        [, $q30] = self::views()['ceo-30'];
        $out['ceo-30-nov28-import']    = ['ceo-30-nov28-import', 'changeNov28Orders', 0, 'CEO', $q30];
        $out['ceo-30-cogs-save']       = ['ceo-30-cogs-save', 'saveCogs', 0, 'CEO', $q30];
        $out['marketing-30-cogs-save'] = ['marketing-30-cogs-save', 'saveCogs', 0, 'Marketing', $q30];
        $out['ceo-30-rts-save']        = ['ceo-30-rts-save', 'saveRts', 0, 'CEO', $q30];
        $out['ceo-30-today-later']     = ['ceo-30-today-later', 'addTodayOrders', 3, 'CEO', self::views()['ceo-30-today'][1]];

        return $out;
    }

    #[DataProvider('plan')]
    public function test_the_fixture_of_the_old_full_compute(string $name, ?string $scenario, int $minutes, string $role, array $query): void
    {
        if (getenv('OWNER_PRIVATE_326_FIXTURES') !== 'write') {
            $this->assertFileExists(self::fixturePath($name));

            return;
        }
        $this->seedDataset();
        if ($scenario) $this->{$scenario}();
        if ($minutes) Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
        $res = $this->summary($role, $query + ['refresh' => 1])->assertOk();
        $this->assertNotEmpty($res->json('rows'), $name);
        @mkdir(dirname(self::fixturePath($name)), 0777, true);
        file_put_contents(self::fixturePath($name), json_encode(self::normal($res->json()), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }
}
