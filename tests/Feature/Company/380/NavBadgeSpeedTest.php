<?php

namespace Tests\Feature\Company\S380;

use App\Services\NavBadgeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Company\Slice368bD\JntCompanyTestCase;

require_once __DIR__ . '/../368b/D/JntCompanyTestCase.php';

/**
 * Spec 380: the nav badges' unmapped item and sender-page counts read every order. With two companies they read them
 * once with no per-order macro_output_pages lookup (OrderPages::distinctValues), are kept per company for 10 minutes,
 * and a mapping write of the company clears them.
 */
class NavBadgeSpeedTest extends JntCompanyTestCase
{
    private function seedOrders(): void
    {
        $this->twoCompanies(); // senders for Shop L and Shop I
        $this->macro('Shop L', ['ITEM_NAME' => 'Soap L']);
        $this->macro('Shop I', ['ITEM_NAME' => 'Soap I']);
        $this->macro('Shop I2', ['ITEM_NAME' => 'Soap I2']);
        $row = fn (int $id, ?string $host) => DB::table('macro_output_pages')->insert(['macro_output_id' => $id, 'host_scope' => $host]);
        $row($this->macro('TELE 1', ['ITEM_NAME' => 'Cream I']), 'incepxion');
        $row($this->macro('TELE 1', ['ITEM_NAME' => 'Cream L']), null);
        $row($this->macro('Old Page', ['ITEM_NAME' => 'Cream L2']), 'likha');
        $this->macro('Old Page', ['ITEM_NAME' => 'Gone']); // no row, no company row: no company's
    }

    private function badges(): array
    {
        (new \ReflectionProperty(NavBadgeService::class, 'cache'))->setValue(null, null);

        return NavBadgeService::counts();
    }

    /** @return array{0: ?int, 1: ?int} [unmapped items, unmapped sender pages] */
    private function pair(): array
    {
        $b = $this->badges();

        return [$b['jnt_item_types'] ?? null, $b['jnt_sender_name'] ?? null];
    }

    public function test_S_380_8_the_counts_are_each_companys(): void
    {
        $this->seedOrders();
        $this->signIn('likha');
        $this->assertSame([3, 2], $this->pair()); // Soap L, Cream L, Cream L2; TELE 1, Old Page
        $this->signIn('incepxion');
        $this->assertSame([3, 2], $this->pair()); // Soap I, Soap I2, Cream I; Shop I2, TELE 1
    }

    public function test_S_380_8_the_counts_read_every_order_once_without_a_per_order_lookup(): void
    {
        $this->seedOrders();
        $this->signIn('incepxion');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->badges();
        $sql = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn ($s) => str_contains($s, '"macro_output"') && preg_match('/"(?:item_type|page_sender|page_jnt)_mappings"/', $s))->values();
        $this->assertNotEmpty($sql);
        $grouped = $sql->filter(fn ($s) => str_contains($s, 'group by "macro_output"."PAGE"'));
        $this->assertCount(3, $grouped, $sql->implode("\n"));
        foreach ($grouped as $s) $this->assertStringNotContainsString('macro_output_pages', $s);
        // macro_output_pages only on the pages the name can't decide.
        foreach ($sql->filter(fn ($s) => str_contains($s, 'macro_output_pages')) as $s) {
            $this->assertMatchesRegularExpression('/"macro_output"\."PAGE" in \(/', $s);
        }
    }

    public function test_S_380_8_the_counts_are_kept_per_company_for_10_minutes(): void
    {
        $this->seedOrders();
        $this->signIn('likha');
        $this->assertSame([3, 2], $this->pair());
        $this->signIn('incepxion');
        $this->assertSame([3, 2], $this->pair());
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_ITEMS_KEY . ':incepxion'));
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_ITEMS_KEY));
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_SENDER_PAGES_KEY . ':incepxion'));
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_SENDER_PAGES_KEY));

        // A new order on a new page: past the minute of the other badges, these two still answer from their cache.
        $this->macro('Shop I3', ['ITEM_NAME' => 'New']);
        $this->pageOf('Shop I3', 'incepxion');
        $this->travel(NavBadgeService::CACHE_SECONDS + 1)->seconds();
        $this->assertSame([3, 2], $this->pair());
        $this->travel(NavBadgeService::UNMAPPED_SECONDS)->seconds();
        $this->assertSame([4, 3], $this->pair());
    }

    public function test_S_380_8_an_item_type_mapping_write_clears_the_companys_item_count(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->seedOrders();
        $this->signIn('likha');
        $this->pair();
        $this->signIn('incepxion');
        $this->assertSame([3, 2], $this->pair());
        $this->macro('Shop I2', ['ITEM_NAME' => 'New']);

        $this->post('/jnt/item-types/save-one', ['item_name' => 'Other', 'item_type' => 'Soap']);

        $this->assertSame([4, 2], $this->pair()); // Soap I, Soap I2, Cream I and New: read again at once
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_ITEMS_KEY), 'the other company\'s count stays');
    }

    /** @return array<string, array{0: callable}> */
    public static function senderWrites(): array
    {
        return [
            'page sender paste' => [fn ($t) => $t->post('/jnt/sender-name', ['bulk_data' => "Shop I2\tSender I2"])],
            'page sender delete' => [fn ($t) => $t->post('/jnt/sender-name/delete/' . DB::table('page_sender_mappings')->where('PAGE', 'Shop I')->value('id'))],
            'item sender save' => [fn ($t) => $t->post('/jnt/item-sender-name/save', ['page' => 'Shop I2', 'item_name' => 'Soap I2', 'sender_name' => 'Sender I2'])],
            'item sender delete' => [function ($t) {
                $id = DB::table('page_sender_mappings')->insertGetId(['PAGE' => 'Shop I', 'SENDER_NAME' => 'X', 'item_name' => 'Soap I',
                    'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);
                Cache::put(NavBadgeService::UNMAPPED_SENDER_PAGES_KEY . ':incepxion', 99, 600);
                $t->post('/jnt/item-sender-name/delete/' . $id);
            }],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('senderWrites')]
    public function test_S_380_8_a_sender_mapping_write_clears_the_companys_sender_count(callable $write): void
    {
        $this->seedOrders();
        $this->signIn('likha');
        $this->pair();
        $this->signIn('incepxion');
        $this->pair();

        $write($this);

        $this->assertFalse(Cache::has(NavBadgeService::UNMAPPED_SENDER_PAGES_KEY . ':incepxion'), 'the writer\'s count is cleared');
        $this->assertFalse(Cache::has(NavBadgeService::CACHE_KEY . ':incepxion'), 'and its badge counts');
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_SENDER_PAGES_KEY), 'the other company\'s count stays');
    }
    /** The J&T account badge: the company's order pages with no J&T page mapping of the company. */
    private function jntCount(): ?int
    {
        return $this->badges()['jnt_acct_mapping'] ?? null;
    }

    public function test_S_380_8_the_jnt_account_count_is_each_companys_and_kept_for_10_minutes(): void
    {
        $this->seedOrders();
        $this->signIn('likha');
        $this->assertSame(3, $this->jntCount()); // Shop L, TELE 1, Old Page
        $this->signIn('incepxion');
        $this->assertSame(3, $this->jntCount()); // Shop I, Shop I2, TELE 1
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_JNT_PAGES_KEY . ':incepxion'));
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_JNT_PAGES_KEY));

        $this->macro('Shop I3', ['ITEM_NAME' => 'New']);
        $this->pageOf('Shop I3', 'incepxion');
        $this->travel(NavBadgeService::CACHE_SECONDS + 1)->seconds();
        $this->assertSame(3, $this->jntCount());
        $this->travel(NavBadgeService::UNMAPPED_SECONDS)->seconds();
        $this->assertSame(4, $this->jntCount());
    }

    /** @return array<string, array{0: callable}> */
    public static function jntWrites(): array
    {
        return [
            'map a page' => [fn ($t, int $account) => $t->post('/jnt/accounts/mapping', ['mappings' => ['Shop I2' => $account]])],
            'unmap a page' => [function ($t, int $account) {
                $t->post('/jnt/accounts/mapping', ['mappings' => ['Shop I2' => $account]]);
                Cache::put(NavBadgeService::UNMAPPED_JNT_PAGES_KEY . ':incepxion', 99, 600);
                $t->post('/jnt/accounts/mapping', ['mappings' => ['Shop I2' => null]]);
            }],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jntWrites')]
    public function test_S_380_8_a_jnt_page_mapping_write_clears_the_companys_count(callable $write): void
    {
        $this->seedOrders();
        $account = DB::table('jnt_accounts')->insertGetId(['label' => 'Acct I', 'eccompanyid' => 'ec', 'customerid' => 'cu',
            'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);
        $this->signIn('likha');
        $this->jntCount();
        $this->signIn('incepxion');
        $this->jntCount();

        $write($this, $account);

        $this->assertFalse(Cache::has(NavBadgeService::UNMAPPED_JNT_PAGES_KEY . ':incepxion'), 'the writer\'s count is cleared');
        $this->assertFalse(Cache::has(NavBadgeService::CACHE_KEY . ':incepxion'), 'and its badge counts');
        $this->assertTrue(Cache::has(NavBadgeService::UNMAPPED_JNT_PAGES_KEY), 'the other company\'s count stays');
    }
}
