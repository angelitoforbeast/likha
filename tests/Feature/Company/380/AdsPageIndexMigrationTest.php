<?php

namespace Tests\Feature\Company\S380;

use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 380: the (host_scope, page_name) index of ads_manager_reports, an online build released on its own. */
class AdsPageIndexMigrationTest extends JntCompanyTestCase
{
    private const FILE = 'database/migrations/later/2026_12_15_380000_add_host_scope_page_name_index_to_ads_manager_reports.php';

    private function indexes(): array
    {
        return collect(Schema::getIndexes('ads_manager_reports'))->mapWithKeys(fn ($i) => [$i['name'] => $i['columns']])->all();
    }

    public function test_S_380_8_the_index_builds_online_and_reruns_safely(): void
    {
        $m = require base_path(self::FILE);
        $this->assertSame('CREATE INDEX `ads_report_host_page_idx` ON `ads_manager_reports` (`host_scope`, `page_name`) ALGORITHM=INPLACE LOCK=NONE', $m->createSql());
        $this->assertArrayNotHasKey('ads_report_host_page_idx', $this->indexes());

        $m->up();
        $m->up(); // rerun: skipped
        $this->assertSame(['host_scope', 'page_name'], $this->indexes()['ads_report_host_page_idx']);

        $m->down();
        $this->assertArrayNotHasKey('ads_report_host_page_idx', $this->indexes());
    }

    public function test_the_index_is_not_in_the_plain_migrate_folder(): void
    {
        $this->assertSame([], glob(base_path('database/migrations/*380000*')));
    }
}
