<?php

namespace Tests\Feature\Chatblast;

use App\Services\Chatbot\ChatbotPageCheck;
use App\Support\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Company\S368b\A\TwoCompanies;

require_once __DIR__ . '/../Company/368b/A/TwoCompanies.php';

/**
 * Spec 405 change 2: the saved field keys the page Check knows (ChatbotPageCheck::storedKeys) are the same keys as the old
 * `DISTINCT key ... LIMIT 5000`, per company, read as DISTINCT page_id, key (the prefix of the new (page_id, key) index).
 */
class ChatbotPageCheckKeysTest extends ChatblastTestCase
{
    use TwoCompanies;

    private const MIGRATION = 'database/migrations/later/2026_12_16_405000_add_page_key_index_to_chatbot_customer_values.php';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_23_100000_create_chatbot_tables.php']]);
        $rows = [
            [1001, 7001, 'phone'], [1001, 7002, 'phone'], [1001, 7001, 'size'], [1001, 7001, '__wait'],
            [2001, 8001, 'phone'], [2001, 8001, 'color'], [2001, 8002, 'color'],
            [3003, 9001, 'orphan_field'], // a page of no company
        ];
        foreach ($rows as [$page, $psid, $key]) {
            DB::table('chatbot_customer_values')->insert(['page_id' => $page, 'psid' => $psid, 'key' => $key, 'value' => 'x', 'updated_at' => now()]);
        }
    }

    /** @return array<int, string> sorted keys of the new read */
    private function storedKeys(): array
    {
        $keys = (new \ReflectionMethod(ChatbotPageCheck::class, 'storedKeys'))->invoke(null);
        sort($keys);

        return $keys;
    }

    /** @return array<int, string> sorted keys of the read before 405 */
    private function before(): array
    {
        $keys = Company::scope(DB::table('chatbot_customer_values'), 'page_id', null, 'id')->distinct()->limit(5000)->pluck('key')->all();
        sort($keys);

        return $keys;
    }

    public function test_S_405_1_each_company_gets_the_same_keys_as_before(): void
    {
        $this->twoCompanies();

        // Two active companies: a page of no company is hidden from both (Company::hidesUnowned).
        foreach (['likha' => ['__wait', 'phone', 'size'], 'incepxion' => ['color', 'phone']] as $co => $want) {
            $got = Company::as($co, fn () => $this->storedKeys());
            $this->assertSame($want, $got, $co);
            $this->assertSame(Company::as($co, fn () => $this->before()), $got, $co . ': same as the old read');
        }
    }

    public function test_S_405_1_one_company_gets_every_key_as_before(): void
    {
        $this->assertSame(['__wait', 'color', 'orphan_field', 'phone', 'size'], $this->storedKeys());
        $this->assertSame($this->before(), $this->storedKeys());
    }

    public function test_S_405_2_the_read_is_distinct_page_and_key_with_the_company_filter(): void
    {
        $this->twoCompanies();
        DB::enableQueryLog();
        Company::as('incepxion', fn () => $this->storedKeys());
        $reads = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'from "chatbot_customer_values"')));

        $this->assertCount(1, $reads);
        $this->assertStringStartsWith('select distinct "page_id", "key" from "chatbot_customer_values" where "page_id" in (?)', $reads[0]);
    }

    private function indexes(): array
    {
        return collect(Schema::getIndexes('chatbot_customer_values'))->mapWithKeys(fn ($i) => [$i['name'] => $i['columns']])->all();
    }

    public function test_S_405_3_the_page_key_index_builds_online_and_reruns_safely(): void
    {
        $m = require base_path(self::MIGRATION);
        $this->assertSame('CREATE INDEX `chatbot_customer_values_page_key_idx` ON `chatbot_customer_values` (`page_id`, `key`) ALGORITHM=INPLACE LOCK=NONE', $m->createSql());
        $this->assertArrayNotHasKey('chatbot_customer_values_page_key_idx', $this->indexes());

        $m->up();
        $m->up(); // rerun: skipped
        $this->assertSame(['page_id', 'key'], $this->indexes()['chatbot_customer_values_page_key_idx']);
        $this->assertSame(['__wait', 'color', 'orphan_field', 'phone', 'size'], $this->storedKeys());

        $m->down();
        $this->assertArrayNotHasKey('chatbot_customer_values_page_key_idx', $this->indexes());
        $this->assertSame([], glob(base_path('database/migrations/*405000*')), 'released by migrate --path, not plain migrate');
    }
}
