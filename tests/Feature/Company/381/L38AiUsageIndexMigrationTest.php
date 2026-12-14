<?php

namespace Tests\Feature\Company\S381;

use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/** Spec 381: the (usage_status, usage_gateway, page_id) index of chatbot_ai_requests, an online build released on its own. */
class L38AiUsageIndexMigrationTest extends JntCompanyTestCase
{
    private const FILE = 'database/migrations/later/2026_12_15_381000_add_usage_page_index_to_chatbot_ai_requests.php';

    private function indexes(): array
    {
        return collect(Schema::getIndexes('chatbot_ai_requests'))->mapWithKeys(fn ($i) => [$i['name'] => $i['columns']])->all();
    }

    public function test_L38_the_ai_usage_index_builds_online_and_reruns_safely(): void
    {
        $m = require base_path(self::FILE);
        $this->assertSame('CREATE INDEX `chatbot_ai_usage_page_idx` ON `chatbot_ai_requests` (`usage_status`, `usage_gateway`, `page_id`) ALGORITHM=INPLACE LOCK=NONE', $m->createSql());
        $this->assertArrayNotHasKey('chatbot_ai_usage_page_idx', $this->indexes());

        $m->up();
        $m->up(); // rerun: skipped
        $this->assertSame(['usage_status', 'usage_gateway', 'page_id'], $this->indexes()['chatbot_ai_usage_page_idx']);

        $m->down();
        $this->assertArrayNotHasKey('chatbot_ai_usage_page_idx', $this->indexes());
    }

    public function test_L38_the_ai_usage_index_is_not_in_the_plain_migrate_folder(): void
    {
        $this->assertSame([], glob(base_path('database/migrations/*381000*')));
    }
}
