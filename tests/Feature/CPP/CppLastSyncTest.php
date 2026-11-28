<?php

namespace Tests\Feature\CPP;

use App\Services\MetaAds\Connections;
use App\Services\MetaAds\Sync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Chatblast\ChatblastTestCase;

/**
 * Spec 323: /ads_manager/cpp shows when the ads were last synced. A sync that changed no rows does not move
 * MAX(ads_manager_reports.updated_at), so for a page whose ad account is checked for the sync the freshness time is the
 * last sync's finish when that is later. The browser part runs in Node from the rendered page, as in CppFreshnessTest.
 */
class CppLastSyncTest extends ChatblastTestCase
{
    private const DAY = '2026-11-29';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('macro_output', function (Blueprint $t) {
            $t->string('TIMESTAMP')->nullable();
            $t->string('STATUS')->nullable();
            if (!Schema::hasColumn('macro_output', 'botcake_ad_id')) $t->string('botcake_ad_id', 64)->nullable();
        });
        Schema::create('ads_manager_reports', function (Blueprint $t) {
            $t->id();
            $t->date('day')->nullable();
            $t->string('page_name');
            $t->string('campaign_id')->nullable();
            $t->string('ad_set_id')->nullable();
            $t->string('ad_id')->nullable();
            $t->decimal('amount_spent_php', 12, 2)->nullable();
            $t->bigInteger('messaging_conversations_started')->nullable();
            $t->bigInteger('impressions')->nullable();
            $t->timestamps();
        });
        Schema::create('ad_campaign_creatives', function (Blueprint $t) {
            $t->id();
            $t->string('ad_id')->nullable()->unique();
            $t->string('campaign_id')->nullable();
            $t->string('account_id')->nullable();
            $t->string('page_name')->nullable();
            $t->timestamps();
        });
        Schema::create('upload_logs', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('type');
            $t->string('disk')->default('local');
            $t->string('path');
            $t->string('original_name');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->default('queued');
            $t->unsignedBigInteger('processed_rows')->default(0);
            $t->unsignedBigInteger('inserted')->default(0);
            $t->unsignedBigInteger('updated')->default(0);
            $t->unsignedBigInteger('skipped')->default(0);
            $t->unsignedBigInteger('error_rows')->default(0);
            $t->json('protected_details')->nullable();
            $t->text('error_message')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
        Artisan::call('migrate', ['--path' => ['database/migrations/2026_10_23_100000_create_chatbot_tables.php']]);
        $this->actingAs($this->user());

        // Two ad accounts on the connection; only 111 is checked for the sync. Page "Synced" runs on 111, page
        // "Upload Only" on 333 (not on any connection: its spend comes from the XLSX upload).
        app(Connections::class)->save($this->user('Marketing', 'ana@example.test')->id, 'EAAB-token', [
            'fb_user_id' => 'fb-ana', 'fb_user_name' => 'Ana FB', 'expires_at' => now()->addDays(50)->timestamp,
            'ad_accounts' => [['id' => '111', 'name' => 'Likha A', 'status' => 1], ['id' => '222', 'name' => 'Likha B', 'status' => 1]],
        ]);
        Sync::setAccounts(['111']);
        $this->creative('Synced', '111');
        $this->creative('Upload Only', '333');
        $this->creative('Unchecked', '222');
    }

    private function creative(string $page, string $account): void
    {
        DB::table('ad_campaign_creatives')->insert(['ad_id' => 'cr-' . uniqid(), 'campaign_id' => 'c-' . $page, 'account_id' => $account, 'page_name' => $page]);
    }

    private function spend(string $page, string $updatedAt, string $day = self::DAY): void
    {
        DB::table('ads_manager_reports')->insert(['day' => $day, 'page_name' => $page, 'campaign_id' => 'c-' . $page, 'ad_id' => 'ad-' . uniqid(),
            'amount_spent_php' => 500, 'messaging_conversations_started' => 10, 'impressions' => 1000,
            'created_at' => $updatedAt, 'updated_at' => $updatedAt]);
    }

    private function sale(string $page, string $timestamp): void
    {
        $day = \DateTime::createFromFormat('H:i d-m-Y', $timestamp)->format('Y-m-d');
        DB::table('macro_output')->insert(['PAGE' => $page, 'TIMESTAMP' => $timestamp, 'ts_date' => $day,
            'STATUS' => 'PROCEED', 'ITEM_NAME' => 'Tripod', 'COD' => '499']);
    }

    /** A finished sync run (upload_logs ads_manager_api, Manila wall clock), range "from to to". */
    private function sync(string $createdAt, string $finishedAt, string $status = 'done', string $from = '2026-11-23', string $to = self::DAY, ?string $error = null): void
    {
        DB::table('upload_logs')->insert([
            'type' => 'ads_manager_api', 'disk' => 'api', 'path' => 'meta', 'original_name' => "Meta API {$from} to {$to}",
            'status' => $status, 'error_message' => $error, 'started_at' => $createdAt, 'finished_at' => $finishedAt,
            'created_at' => $createdAt, 'updated_at' => $finishedAt,
        ]);
    }

    private function cpp(string $start = self::DAY, string $end = self::DAY)
    {
        return $this->get('/ads_manager/cpp?start=' . $start . '&end=' . $end)->assertOk();
    }

    private function js(string $html, string $script, array $env = []): array
    {
        $node = (new ExecutableFinder())->find('node');
        if ($node === null) $this->markTestSkipped('Node is not installed.');
        $this->assertSame(1, preg_match('/^\s*const freshness\s*=.*;$/m', $html, $data), 'the page embeds const freshness');
        $this->assertSame(1, preg_match('#// cpp-freshness:begin(.*?)// cpp-freshness:end#s', $html, $block), 'the page has the freshness block');
        $file = tempnam(sys_get_temp_dir(), 'cppsync') . '.cjs';
        file_put_contents($file, trim($data[0]) . "\n" . $block[1] . "\nconst out = {};\n" . $script . "\nconsole.log(JSON.stringify(out));\n");
        $p = new Process([$node, $file], null, $env ?: null);
        $p->run();
        @unlink($file);
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_S_323_3_1_a_sync_that_changed_no_rows_still_moves_the_ads_time(): void
    {
        $this->spend('Synced', '2026-11-29 05:05:20');
        $this->sync('2026-11-29 05:05:00', '2026-11-29 05:05:20');
        $this->sync('2026-11-29 06:04:10', '2026-11-29 06:05:40'); // changed nothing: updated_at stays 05:05

        $res = $this->cpp();
        $this->assertSame(['ads' => '2026-11-29 06:05', 'order' => null, 'sync' => '2026-11-29 06:05'], $res->viewData('freshness')['Synced'][self::DAY]);

        $out = $this->js($res->getContent(), "out.line = cppFreshLine(['Synced'], null);");
        $this->assertSame(['text' => 'Ads spend as of Nov 29, 6:05 AM (last sync) · Last order: none', 'warn' => false], $out['line']);
    }

    public function test_S_323_3_1_an_upload_after_the_sync_shows_the_upload_time_without_the_sync_note(): void
    {
        $this->sync('2026-11-29 06:04:10', '2026-11-29 06:05:40');
        $this->spend('Synced', '2026-11-29 07:30:00');

        $res = $this->cpp();
        $this->assertSame(['ads' => '2026-11-29 07:30', 'order' => null, 'sync' => '2026-11-29 06:05'], $res->viewData('freshness')['Synced'][self::DAY]);
        $out = $this->js($res->getContent(), "out.line = cppFreshLine(['Synced'], null);");
        $this->assertSame('Ads spend as of Nov 29, 7:30 AM · Last order: none', $out['line']['text']);
    }

    public function test_S_323_3_2_a_page_whose_account_is_not_synced_keeps_its_rows_time(): void
    {
        $this->spend('Upload Only', '2026-11-29 05:05:00');
        $this->spend('Unchecked', '2026-11-29 04:00:00');
        $this->spend('No Creative', '2026-11-29 03:00:00');
        $this->sync('2026-11-29 06:04:10', '2026-11-29 06:05:40');

        $f = $this->cpp()->viewData('freshness');
        $this->assertSame(['ads' => '2026-11-29 05:05', 'order' => null], $f['Upload Only'][self::DAY]);
        $this->assertSame(['ads' => '2026-11-29 04:00', 'order' => null], $f['Unchecked'][self::DAY]);
        $this->assertSame(['ads' => '2026-11-29 03:00', 'order' => null], $f['No Creative'][self::DAY]);
    }

    public function test_S_323_3_3_a_failed_last_sync_keeps_the_last_good_time_and_says_it_failed(): void
    {
        $this->spend('Synced', '2026-11-29 04:00:00');
        $this->sync('2026-11-29 05:04:10', '2026-11-29 05:05:40');
        $this->sync('2026-11-29 06:05:00', '2026-11-29 06:07:30', 'failed', error: 'Stopped: did not finish');

        $res = $this->cpp();
        $this->assertSame(['ads' => '2026-11-29 05:05', 'order' => null, 'sync' => '2026-11-29 05:05', 'failed' => '2026-11-29 06:07'],
            $res->viewData('freshness')['Synced'][self::DAY]);

        $out = $this->js($res->getContent(), "out.line = cppFreshLine(['Synced'], null);");
        $this->assertSame('Ads spend as of Nov 29, 5:05 AM (last sync) (last sync failed 06:07) · Last order: none', $out['line']['text']);
    }

    public function test_S_323_3_3_a_partial_run_that_skipped_the_pages_account_counts_as_failed_for_it(): void
    {
        $this->spend('Synced', '2026-11-29 04:00:00');
        $this->sync('2026-11-29 05:04:10', '2026-11-29 05:05:40');
        $this->sync('2026-11-29 06:05:00', '2026-11-29 06:06:00', 'partial', error: 'act_111: rate limited, skipped');
        $f = $this->cpp()->viewData('freshness');
        $this->assertSame(['ads' => '2026-11-29 05:05', 'order' => null, 'sync' => '2026-11-29 05:05', 'failed' => '2026-11-29 06:06'], $f['Synced'][self::DAY]);

        // A partial run whose problems are another connection and another account still read this page's account.
        $this->sync('2026-11-29 07:05:00', '2026-11-29 07:06:00', 'partial', error: "Ben FB: needs Reconnect\nact_222: no data for Nov 29 (failed)");
        $f = $this->cpp()->viewData('freshness');
        $this->assertSame(['ads' => '2026-11-29 07:06', 'order' => null, 'sync' => '2026-11-29 07:06'], $f['Synced'][self::DAY]);
    }

    public function test_S_323_3_4_a_sync_does_not_apply_to_dates_before_its_from_date(): void
    {
        $this->spend('Synced', '2026-11-21 23:00:00', '2026-11-21');
        $this->spend('Synced', '2026-11-23 10:00:00', '2026-11-23');
        $this->sync('2026-11-29 06:04:10', '2026-11-29 06:05:40', 'done', '2026-11-23', self::DAY);

        $old = $this->cpp('2026-11-20', '2026-11-22');
        $this->assertSame(['ads' => '2026-11-21 23:00', 'order' => null], $old->viewData('freshness')['Synced']['2026-11-21']);
        $out = $this->js($old->getContent(), "out.line = cppFreshLine(null, null);");
        $this->assertSame('Ads spend as of Nov 21, 11:00 PM · Last order: none', $out['line']['text']);

        $f = $this->cpp('2026-11-21', '2026-11-23')->viewData('freshness')['Synced'];
        $this->assertSame(['ads' => '2026-11-21 23:00', 'order' => null], $f['2026-11-21']);
        $this->assertSame(['ads' => '2026-11-29 06:05', 'order' => null, 'sync' => '2026-11-29 06:05'], $f['2026-11-23']);
    }

    public function test_S_323_3_5_the_amount_spent_tooltip_uses_the_same_time_as_the_line(): void
    {
        $this->spend('Synced', '2026-11-29 05:05:20');
        $this->sale('Synced', '05:50 29-11-2026');
        $this->sync('2026-11-29 06:04:10', '2026-11-29 06:05:40');

        $out = $this->js($this->cpp()->getContent(), "out.tip = cppFreshTip('Synced', null); out.day = cppFreshTip('Synced', ['2026-11-29']); out.line = cppFreshLine(['Synced'], null);");
        $this->assertSame('Ads spend updated Nov 29, 6:05 AM (last sync) · Last order Nov 29, 5:50 AM', $out['tip']);
        $this->assertSame($out['tip'], $out['day']);
        $this->assertStringStartsWith('Ads spend as of Nov 29, 6:05 AM (last sync)', $out['line']['text']);
    }

    public function test_S_323_3_6_the_behind_orders_warning_measures_against_the_sync_time(): void
    {
        // Rows last changed at 05:05; orders until 06:50. Without the sync time that is 1 h 45 min behind (a warning);
        // the sync at 06:05 makes it 45 min, no warning.
        $this->spend('Synced', '2026-11-29 05:05:00');
        $this->sale('Synced', '06:50 29-11-2026');
        $this->sync('2026-11-29 06:04:10', '2026-11-29 06:05:40');

        $out = $this->js($this->cpp()->getContent(), "out.line = cppFreshLine(['Synced'], null);");
        $this->assertSame(['text' => 'Ads spend as of Nov 29, 6:05 AM (last sync) · Last order Nov 29, 6:50 AM', 'warn' => false], $out['line']);

        $this->sale('Synced', '07:15 29-11-2026');
        $out = $this->js($this->cpp()->getContent(), "out.line = cppFreshLine(['Synced'], null);");
        $this->assertSame(['text' => 'Ads spend as of Nov 29, 6:05 AM (last sync) · Last order Nov 29, 7:15 AM (ads spend is 1 h 10 min behind orders; CPP may look low)', 'warn' => true], $out['line']);
    }

    public function test_S_323_3_7_the_sync_time_is_the_manila_wall_clock_whatever_the_viewer_zone(): void
    {
        $this->spend('Synced', '2026-11-29 05:05:00');
        $this->sync('2026-11-29 23:58:10', '2026-11-29 23:59:40');

        $res = $this->cpp();
        $this->assertSame('2026-11-29 23:59', $res->viewData('freshness')['Synced'][self::DAY]['ads']);
        foreach (['America/Los_Angeles', 'Asia/Tokyo', 'UTC'] as $tz) {
            $out = $this->js($res->getContent(), "out.line = cppFreshLine(['Synced'], null);", ['TZ' => $tz]);
            $this->assertSame('Ads spend as of Nov 29, 11:59 PM (last sync) · Last order: none', $out['line']['text'], $tz);
        }
    }
}
