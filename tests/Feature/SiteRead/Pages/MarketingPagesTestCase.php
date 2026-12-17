<?php

namespace Tests\Feature\SiteRead\Pages;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Feature\SiteRead\SiteReadTestCase;

/**
 * Spec 396: the made-up marketing data that the site pages (Ads Daily Output, the CPP timeline's three views, Retrieve)
 * and their page reads are compared on. sqlite in memory, the clock 2026-12-05 10:00 Manila (SiteReadTestCase).
 *
 * Shop A (page 1001, Pancake 5001), Shop B (page 1002, Pancake 5002).
 * - Ads: a1 (Shop A, Tripod set) spent Dec 3, nothing Dec 4, again Dec 5 (back on), its set's budget 500 → 700 (up);
 *   a2 (same set) made Dec 5 (new); b1 (Shop B, Fan set) spent Dec 3 and 4, nothing Dec 5 (turned off).
 * - Orders: a1 two on Dec 5 (09:15, 09:40), b1 one on Dec 4 (11:30), one more Shop A order on Dec 4 (Ana Cruz, 08:10).
 * - CPP snapshots: Dec 4 10AM for Shop A; hourly spend H09/H10 on Dec 4 and Dec 5 for Shop A; an ads upload Dec 4 14:00.
 * - Pancake conversations: Lia Nobody (Dec 4, a phone in her chat), Ana Cruz (Dec 4, has an order: not listed),
 *   Ben Psid (Dec 4, a PSID with no order), Cara Today (Dec 5).
 * People: CEO 501, Marketing 502, Data Encoder 503 (no marketing link in the menu), inactive Marketing 505.
 */
abstract class MarketingPagesTestCase extends SiteReadTestCase
{
    protected const CEO = 501;
    protected const MARKETING = 502;
    protected const ENCODER = 503;
    protected const GONE = 505;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(AllowedIpMiddleware::class);
        $this->withoutVite();
        $this->marketingTables();
        $this->people();
        $this->world();
    }

    protected function marketingTables(): void
    {
        Artisan::call('migrate', ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_05_22_140000_create_ad_catalog_table.php',
            'database/migrations/2026_12_04_352000_add_ad_created_day_to_ad_catalog.php',
            'database/migrations/2026_04_24_000009_create_daily_page_primary_item_table.php',
            'database/migrations/2026_11_03_100000_add_replaced_by_to_page_settings.php',
            'database/migrations/2026_11_12_100000_add_source_to_page_settings.php',
            'database/migrations/2026_11_25_100000_add_ads_daily_output_nav_link.php',
            'database/migrations/2026_05_13_120000_create_cpp_snapshots_table.php',
            'database/migrations/2026_01_13_135100_create_pancake_conversations_table.php',
            'database/migrations/2026_11_05_100000_add_psid_to_pancake_conversations.php',
        ], '--force' => true]);
        Schema::create('employee_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('employee_code')->nullable();
            $t->string('role')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('tasks', function (Blueprint $t) { // counted by the layout's view composer
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name');
            $t->string('campaign_name')->nullable();
            $t->string('ad_set_id')->nullable();
            $t->string('ad_set_name')->nullable();
            $t->string('campaign_id')->nullable();
            $t->string('ad_id')->default('');
            $t->decimal('ad_set_budget', 12, 2)->nullable();
            $t->string('ad_set_budget_type')->nullable();
            $t->bigInteger('results')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
            $t->bigInteger('messaging_conversations_started')->nullable();
            $t->bigInteger('purchases')->nullable();
            $t->bigInteger('impressions')->nullable();
            $t->timestamps();
            $t->unique(['day', 'campaign_id', 'ad_set_id', 'ad_id'], 'ads_report_day_campaign_adset_ad_unique');
            $t->index(['ad_id'], 'ads_report_adid_idx');
            $t->index(['page_name', 'day'], 'ads_report_page_day_idx');
        });
        Schema::create('page_item_settings', function (Blueprint $t) {
            $t->id();
            $t->string('page_name');
            $t->string('item_name');
            $t->decimal('rts_pct', 5, 2)->nullable();
            $t->string('promo', 255)->default('NONE');
            $t->integer('mode_cod_int')->nullable();
            $t->date('effective_date');
            $t->timestamps();
        });
        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            $t->string('TIMESTAMP')->nullable();
            $t->string('PAGE')->nullable();
            $t->string('STATUS')->nullable();
            $t->string('ITEM_NAME')->nullable();
            $t->string('COD')->nullable();
            $t->string('fb_name')->nullable();
            $t->string('SHOP DETAILS')->nullable();
            $t->string('CUSTOMER_NAME')->nullable();
            $t->date('ts_date')->nullable();
            $t->string('botcake_ad_id', 64)->nullable();
            $t->string('botcake_psid', 64)->nullable();
            $t->index('ts_date');
            $t->index('botcake_ad_id', 'macro_output_botcake_ad_id_idx');
        });
        Schema::create('upload_logs', function (Blueprint $t) {
            $t->id();
            $t->string('type')->nullable();
            $t->timestamps();
        });
        Schema::create('pancake_id', function (Blueprint $t) {
            $t->id();
            $t->string('pancake_page_id');
            $t->string('pancake_page_name');
            $t->timestamps();
        });
        // Retrieve on sqlite: the name match is case-insensitive and ignores trailing spaces, as MySQL's collation.
        DB::connection()->getPdo()->sqliteCreateCollation('NOCASE', fn ($a, $b) => strcmp(
            mb_strtolower(rtrim((string) $a, ' ')), mb_strtolower(rtrim((string) $b, ' '))
        ));
        // The bucket grid reads the upload minute with MySQL's HOUR() and MINUTE().
        DB::connection()->getPdo()->sqliteCreateFunction('HOUR', fn ($d) => $d === null ? null : (int) substr((string) $d, 11, 2), 1);
        DB::connection()->getPdo()->sqliteCreateFunction('MINUTE', fn ($d) => $d === null ? null : (int) substr((string) $d, 14, 2), 1);
    }

    protected function people(): void
    {
        foreach ([self::CEO => 'CEO', self::MARKETING => 'Marketing Staff 1', self::ENCODER => 'Data Encoder', self::GONE => 'Marketing Staff 1'] as $id => $role) {
            DB::table('users')->insert(['id' => $id, 'name' => "Person {$id}", 'email' => "p{$id}@example.test", 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('employee_profiles')->insert(['user_id' => $id, 'name' => "Person {$id}", 'role' => $role, 'status' => $id === self::GONE ? 'Inactive' : 'Active']);
        }
        // The Ads Daily Output link is shown to Marketing (the link's own migration shows it to CEO only).
        $link = DB::table('nav_links')->where('route_url', '/ads_manager/daily-output')->value('id');
        DB::table('nav_link_role_visibility')->updateOrInsert(['nav_link_id' => $link, 'role' => 'Marketing Staff 1'], ['is_visible' => true]);
    }

    protected function world(): void
    {
        $this->page('Shop A', '1001');
        $this->page('Shop B', '1002');
        DB::table('pancake_id')->insert([['pancake_page_id' => '5001', 'pancake_page_name' => 'Shop A'], ['pancake_page_id' => '5002', 'pancake_page_name' => 'Shop B']]);

        $ca = ['ca', 'Shop A | TRIPOD | FB'];
        $sa = ['sa1', 'Tripod set'];
        $cb = ['cb', 'Shop B | FAN | FB'];
        $sb = ['sb1', 'Fan set'];
        $this->catalogAd('a1', '2026-11-20', 'Shop A', $ca, $sa);
        $this->catalogAd('a2', '2026-12-05', 'Shop A', $ca, $sa);
        $this->catalogAd('b1', '2026-11-01', 'Shop B', $cb, $sb);
        $this->adRow('2026-12-03', 'Shop A', $ca, $sa, 'a1', 100, 500, 10, 1);
        $this->adRow('2026-12-04', 'Shop A', $ca, $sa, 'a1', 0, 500, 0, 0);
        $this->adRow('2026-12-05', 'Shop A', $ca, $sa, 'a1', 150, 700, 15, 2);
        $this->adRow('2026-12-05', 'Shop A', $ca, $sa, 'a2', 20, 700, 2, 0);
        $this->adRow('2026-12-03', 'Shop B', $cb, $sb, 'b1', 80, 300, 8, 1);
        $this->adRow('2026-12-04', 'Shop B', $cb, $sb, 'b1', 90, 300, 9, 1);
        $this->adRow('2026-12-05', 'Shop B', $cb, $sb, 'b1', 0, 300, 0, 0);

        DB::table('page_item_settings')->insert(['page_name' => 'Shop A', 'item_name' => 'Tripod', 'promo' => '499 FREE SF', 'rts_pct' => 20,
            'effective_date' => '2026-11-01', 'mode_cod_int' => 499]);
        DB::table('daily_page_primary_item')->insert(['ts_date' => '2026-12-04', 'page_label' => 'Shop A', 'page_key' => 'shop a',
            'primary_item' => 'Tripod', 'primary_item_key' => 'tripod', 'primary_orders' => 3, 'total_orders_all' => 3,
            'computed_at' => '2026-12-04 12:00:00', 'primary_mode_cod' => 499]);
        DB::table('page_settings')->insert(['page_name' => 'Shop A', 'provider' => 'chatbot', 'key' => 'picture', 'value' => 'https://cdn.example.test/a.jpg',
            'is_secret' => false, 'active' => true, 'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-11-01 08:00:00']);

        $this->order('Shop A', '2026-12-05', '09:15', 'a1', 'Dina Buyer');
        $this->order('Shop A', '2026-12-05', '09:40', 'a1', 'Eli Buyer');
        $this->order('Shop B', '2026-12-04', '11:30', 'b1', 'Fe Buyer', 'Fan', '899');
        $this->order('Shop A', '2026-12-04', '08:10', null, 'Ana Cruz');

        $this->snapshot('2026-12-04', '10AM', 'Shop A', 50, 2, '2026-12-04 10:05:00');
        foreach (['2026-12-04', '2026-12-05'] as $day) {
            $this->snapshot($day, 'H08', 'Shop A', 60, 0, $day . ' 09:10:00', 30.0, 6.0);
            $this->snapshot($day, 'H09', 'Shop A', 100, 0, $day . ' 10:10:00', 50.0, 10.0);
        }
        DB::table('upload_logs')->insert(['type' => 'ads_manager_reports', 'created_at' => '2026-12-04 14:00:00', 'updated_at' => '2026-12-04 14:00:00']);

        $this->conversation('5001', 'Lia Nobody', 'hi po 0917 123 4567 pa-order', '2026-12-04 10:00:00');
        $this->conversation('5001', 'Ana Cruz', 'order ko', '2026-12-04 08:00:00');
        $this->conversation('5002', 'Ben Psid', "line one\nline two", '2026-12-04 12:30:00', 'PSID-77');
        $this->conversation('5001', 'Cara Today', 'today', '2026-12-05 09:00:00');
    }

    protected function catalogAd(string $adId, string $firstStarted, string $page, array $campaign, array $adSet): void
    {
        DB::table('ad_catalog')->insert(['ad_id' => $adId, 'first_started' => $firstStarted, 'ad_created_day' => $firstStarted, 'page_name' => $page,
            'campaign_id' => $campaign[0], 'campaign_name' => $campaign[1], 'ad_set_id' => $adSet[0], 'ad_set_name' => $adSet[1],
            'created_at' => now(), 'updated_at' => now()]);
    }

    protected function adRow(string $day, string $page, array $campaign, array $adSet, string $adId, float $spend, ?float $budget, int $messages, int $purchases): void
    {
        DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => $page, 'campaign_id' => $campaign[0], 'campaign_name' => $campaign[1],
            'ad_set_id' => $adSet[0], 'ad_set_name' => $adSet[1], 'ad_id' => $adId, 'ad_set_budget' => $budget, 'ad_set_budget_type' => 'daily',
            'amount_spent_php' => $spend, 'results' => 0, 'messaging_conversations_started' => $messages, 'purchases' => $purchases,
            'impressions' => $messages * 100, 'created_at' => $day . ' 08:00:00', 'updated_at' => $day . ' 09:46:00']);
    }

    protected function order(string $page, string $day, string $hm, ?string $adId, string $fbName, string $item = 'Tripod', string $cod = '499'): void
    {
        DB::table('macro_output')->insert(['TIMESTAMP' => $hm . ' ' . date('d-m-Y', strtotime($day)), 'PAGE' => $page, 'STATUS' => 'PROCEED',
            'ITEM_NAME' => $item, 'COD' => $cod, 'fb_name' => $fbName, 'SHOP DETAILS' => $page . ' Main Branch', 'ts_date' => $day,
            'botcake_ad_id' => $adId, 'CUSTOMER_NAME' => $fbName]);
    }

    protected function snapshot(string $day, string $bucket, string $page, float $spent, int $orders, string $at, ?float $cpi = null, ?float $cpm = null): void
    {
        DB::table('cpp_snapshots')->insert(['snapshot_date' => $day, 'snapshot_bucket' => $bucket, 'snapshot_at' => $at, 'page_name' => $page,
            'page_key' => strtolower(str_replace(' ', '', $page)), 'item_names' => 'Tripod', 'amount_spent' => $spent, 'orders' => $orders,
            'proceed_orders' => $orders, 'cpp' => $orders > 0 ? $spent / $orders : null, 'cpi' => $cpi, 'cpm' => $cpm,
            'saved_by_user_email' => 'saver@example.test', 'created_at' => $at, 'updated_at' => $at]);
    }

    protected function conversation(string $pageId, string $name, string $chat, string $createdAt, ?string $psid = null): void
    {
        DB::table('pancake_conversations')->insert(['pancake_page_id' => $pageId, 'full_name' => $name, 'psid' => $psid,
            'customers_chat' => $chat, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
    }

    /** The site page, signed in as $userId. */
    protected function web(string $uri, int $userId = self::CEO): TestResponse
    {
        return $this->actingAs(User::findOrFail($userId))->get($uri);
    }

    protected function webJson(string $uri, int $userId = self::CEO): TestResponse
    {
        return $this->actingAs(User::findOrFail($userId))->getJson($uri);
    }

    /** A signed page read of $key as the site user $siteUser (null: none sent). */
    protected function pageRead(string $key, string $query = '', ?int $siteUser = self::CEO, array $o = []): TestResponse
    {
        $q = $siteUser === null ? $query : ltrim($query . '&site_user=' . $siteUser, '&');

        return $this->read('page/' . $key, $q, $o);
    }

    /** Spec 398: a page read answers the 393 envelope {key, built_at, data, meta} at the top level (no 357 wrapper). */
    protected function okData(TestResponse $r, int $status = 200): array
    {
        $r->assertStatus($status);
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $j = json_decode($r->getContent(), true);
        $this->assertSame(['key', 'built_at', 'data', 'meta'], array_keys($j));

        return $j;
    }
}
