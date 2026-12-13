<?php

namespace Tests\Feature\Company\Slice368dC;

require_once __DIR__ . '/SliceCTestCase.php';

use App\Jobs\CreateJntOrder;
use App\Jobs\ImportMacroFromGoogleSheet;
use App\Models\JntAccount;
use App\Models\MacroImportRun;
use App\Models\PageJntMapping;
use App\Services\Imports\MacroImportStarter;
use App\Services\OrderEncode\OrderChannels;
use App\Services\OrderEncode\OrderPages;
use App\Support\Company;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368d amendment C1: Q1 the J&T sender-name and account mappings are per company (a channel name such as
 * "TELE Ana" mapped by two companies), Q3 "Delete all" on one company empties the order company rows too, Q5 the macro
 * import lock and its running-run check are per company. Each two-company test fails before the amendment.
 */
class AmendmentC1Test extends SliceCTestCase
{
    private function rows(string $page): array
    {
        return DB::table('page_sender_mappings')->where('PAGE', $page)->orderBy('id')->get(['SENDER_NAME', 'host_scope'])
            ->map(fn ($r) => [$r->SENDER_NAME, $r->host_scope])->all();
    }

    // ---- Q1 ----

    public function test_S_368d_C1a_a_channel_name_gets_a_sender_name_per_company(): void
    {
        $this->twoCompanies();
        OrderChannels::set('tele,rid', 'incepxion'); // likha's list is the seed (tele among them)

        $this->signIn('incepxion');
        $this->post('/jnt/sender-name', ['bulk_data' => "TELE Ana\tSHOP I TELE"])->assertRedirect()->assertSessionHas('success');
        $likha = $this->signIn('likha');
        $this->post('/jnt/sender-name', ['bulk_data' => "TELE Ana\tSHOP L TELE"])->assertRedirect()->assertSessionHas('success');
        $this->post('/jnt/item-sender-name/save', ['page' => 'TELE Ana', 'item_name' => 'Soap', 'sender_name' => 'SHOP L SOAP'])->assertRedirect();
        $this->assertSame([['SHOP I TELE', 'incepxion'], ['SHOP L TELE', null], ['SHOP L SOAP', null]], $this->rows('TELE Ana'));

        // Each company lists, checks and deletes only its own rows.
        $mine = fn () => collect($this->get('/jnt/sender-name')->assertOk()->viewData('mappings')->items())->where('PAGE', 'TELE Ana')->pluck('SENDER_NAME')->sort()->values()->all();
        $this->assertSame(['SHOP L SOAP', 'SHOP L TELE'], $mine());
        $incRow = (int) DB::table('page_sender_mappings')->where('SENDER_NAME', 'SHOP I TELE')->value('id');
        $this->post('/jnt/sender-name/delete/' . $incRow)->assertNotFound();

        $this->signIn('incepxion');
        $this->assertSame(['SHOP I TELE'], $mine());
        $this->post('/jnt/sender-name/delete/' . DB::table('page_sender_mappings')->where('SENDER_NAME', 'SHOP L TELE')->value('id'))->assertNotFound();
        $this->post('/jnt/item-sender-name/delete/' . DB::table('page_sender_mappings')->where('SENDER_NAME', 'SHOP L SOAP')->value('id'))->assertNotFound();
        $this->post('/jnt/sender-name/delete/' . $incRow)->assertRedirect();
        $this->assertSame([['SHOP L TELE', null], ['SHOP L SOAP', null]], $this->rows('TELE Ana'));

        // Another company's page is still refused, and a name that is no channel of the company too.
        $this->post('/jnt/sender-name', ['bulk_data' => "Shop L\tX\nFF Bea\tY"])->assertRedirect();
        $this->assertSame([], $this->rows('FF Bea'));
        $this->assertFalse(DB::table('page_sender_mappings')->where('SENDER_NAME', 'X')->exists());
        $this->post('/jnt/item-sender-name/save', ['page' => 'Shop L', 'item_name' => 'Soap', 'sender_name' => 'Z'])->assertNotFound();
    }

    public function test_S_368d_C1a_a_channel_name_gets_a_jnt_account_per_company(): void
    {
        $this->twoCompanies();
        OrderChannels::set('tele,rid', 'incepxion');
        $l = $this->macro('TELE Ana');
        $this->stamp($l, 'likha');
        $this->stamp($i = $this->macro('TELE Ana'), 'incepxion');
        $this->macro('Shop I');

        $this->signIn('likha');
        $al = JntAccount::create(['label' => 'Acct L', 'eccompanyid' => 'EC-AL', 'customerid' => 'C']);
        $this->post('/jnt/accounts/mapping', ['mappings' => ['TELE Ana' => $al->id]])->assertRedirect();
        $this->signIn('incepxion');
        $ai = JntAccount::create(['label' => 'Acct I', 'eccompanyid' => 'EC-AI', 'customerid' => 'C']);
        $this->post('/jnt/accounts/mapping', ['mappings' => ['TELE Ana' => $ai->id]])->assertRedirect(); // no unique clash

        $this->assertSame([[$al->id, null], [$ai->id, 'incepxion']], DB::table('page_jnt_mappings')->where('page', 'TELE Ana')->orderBy('id')
            ->get(['jnt_account_id', 'host_scope'])->map(fn ($r) => [(int) $r->jnt_account_id, $r->host_scope])->all());
        $r = $this->get('/jnt/accounts/mapping')->assertOk();
        $this->assertSame(['Shop I', 'TELE Ana'], $r->viewData('pages')->all());
        $this->assertSame([$ai->id], $r->viewData('mappings')->pluck('jnt_account_id')->map(fn ($v) => (int) $v)->values()->all());
        $this->assertSame([$al->id, $ai->id], [
            (int) Company::as('likha', fn () => PageJntMapping::where('page', 'TELE Ana')->value('jnt_account_id')),
            (int) Company::as('incepxion', fn () => PageJntMapping::where('page', 'TELE Ana')->value('jnt_account_id')),
        ]);

        // Clearing incepxion's mapping leaves likha's.
        $this->post('/jnt/accounts/mapping', ['mappings' => ['TELE Ana' => null]])->assertRedirect();
        $this->assertSame([$al->id], DB::table('page_jnt_mappings')->where('page', 'TELE Ana')->pluck('jnt_account_id')->map(fn ($v) => (int) $v)->all());
    }

    /** The booking of a channel order reads its company's sender name and J&T account, never the other company's. */
    public function test_S_368d_C1a_channel_orders_book_with_their_companys_mappings(): void
    {
        $this->twoCompanies();
        $seen = new \ArrayObject();
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(['jnt.test/*' => function (Request $req) use ($seen) {
            $li = json_decode($req->data()['logistics_interface'] ?? '{}', true) ?: [];
            $seen[] = [(string) ($req->data()['eccompanyid'] ?? ''), (string) ($li['sender']['name'] ?? '')];
            $tx = (string) ($li['txlogisticid'] ?? '');

            return Http::response(['responseitems' => [['success' => 'true', 'txlogisticid' => $tx, 'mailno' => '7' . substr($tx, -8)]]]);
        }]);
        config(['jnt.base_url' => 'https://jnt.test',
            'jnt.credentials' => ['eccompanyid' => 'EC-L', 'customerid' => 'CU-L', 'secret' => 'secret-l', 'api_key' => null]]);
        foreach (['eccompanyid' => 'EC-I', 'customerid' => 'CU-I', 'secret' => Crypt::encryptString('secret-i')] as $k => $v) {
            DB::table('app_settings')->insert(['key' => 'company.incepxion.' . Company::CONFIG_PREFIX . 'jnt.credentials.' . $k, 'value' => $v]);
        }
        foreach ([null, 'incepxion'] as $host) {
            DB::table('sender_addresses')->insert(['jnt_sender_phone' => '09110000001', 'jnt_sender_prov' => 'CEBU', 'jnt_sender_city' => 'CEBU CITY',
                'jnt_sender_area' => 'LAHUG', 'jnt_sender_address' => 'warehouse', 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('page_sender_mappings')->insert(['PAGE' => 'TELE Ana', 'SENDER_NAME' => $host ? 'SENDER I' : 'SENDER L',
                'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
        }
        $ai = Company::as('incepxion', fn () => JntAccount::create(['label' => 'Acct I', 'eccompanyid' => 'EC-AI', 'customerid' => 'CU-AI']));
        DB::table('page_jnt_mappings')->insert(['page' => 'TELE Ana', 'jnt_account_id' => $ai->id, 'host_scope' => 'incepxion', 'created_at' => now(), 'updated_at' => now()]);
        Company::flush();

        $l = $this->macro('TELE Ana');
        $this->stamp($l, 'likha');
        $i = $this->macro('TELE Ana');
        $this->stamp($i, 'incepxion');
        foreach ([$i, $l] as $order) {
            (new CreateJntOrder((int) DB::table('jnt_shipments')->insertGetId(['macro_output_id' => $order, 'status' => 'NEW',
                'created_at' => now(), 'updated_at' => now()])))->handle();
        }

        // incepxion: its account and its sender name; likha (no account mapping of its own): its config and its sender name.
        $this->assertSame([['EC-AI', 'SENDER I'], ['EC-L', 'SENDER L']], $seen->getArrayCopy());
    }

    public function test_S_368d_C1a_one_company_mapping_screens_send_todays_sql_and_write_null(): void
    {
        $this->senderOf('Shop L', 'Sender L');
        $this->macro('Shop L');
        $this->signIn('likha');
        $acct = JntAccount::create(['label' => 'Acct L', 'eccompanyid' => 'E', 'customerid' => 'C']);
        $sql = $this->sqlOf(function () use ($acct) {
            $this->get('/jnt/sender-name')->assertOk();
            $this->get('/jnt/item-sender-name?date_from=2026-12-01&date_to=2026-12-01')->assertOk();
            $this->get('/jnt/accounts/mapping')->assertOk();
            $this->get('/jnt/waybills/sender-name?date=2026-12-01')->assertOk();
            $this->post('/jnt/sender-name', ['bulk_data' => "Shop L\tSender L2"])->assertRedirect();
            $this->post('/jnt/item-sender-name/save', ['page' => 'Shop L', 'item_name' => 'Soap', 'sender_name' => 'S'])->assertRedirect();
            $this->post('/jnt/accounts/mapping', ['mappings' => ['Shop L' => $acct->id]])->assertRedirect();
            $this->post('/jnt/sender-name/delete/' . DB::table('page_sender_mappings')->where('SENDER_NAME', 'Sender L2')->value('id'))->assertRedirect();
        });
        $mapping = array_values(array_filter($sql, fn ($s) => str_contains($s, 'page_sender_mappings') || str_contains($s, 'page_jnt_mappings')));
        $this->assertNotSame([], $mapping);
        $this->assertStringNotContainsString('host_scope', implode("\n", $mapping));
        $this->assertSame(0, DB::table('page_sender_mappings')->whereNotNull('host_scope')->count()
            + DB::table('page_jnt_mappings')->whereNotNull('host_scope')->count());
    }

    public function test_S_368d_C1a_the_migration_is_one_statement_per_change_and_rerun_safe(): void
    {
        $m = require base_path('database/migrations/2026_12_12_368550_add_host_scope_to_jnt_mapping_tables.php');
        $this->assertSame('ALTER TABLE `page_sender_mappings` ADD COLUMN `host_scope` VARCHAR(20) NULL, ALGORITHM=INSTANT', $m->addHostScopeSql('page_sender_mappings'));
        $this->assertSame("ALTER TABLE `page_jnt_mappings` ADD COLUMN `host_key` VARCHAR(20) AS (COALESCE(`host_scope`, '')) VIRTUAL, ALGORITHM=INSTANT", $m->addHostKeySql());
        $this->assertSame('ALTER TABLE `page_jnt_mappings` DROP INDEX `page_jnt_mappings_page_unique`, ADD UNIQUE `page_jnt_mappings_page_company_unique` (`page`, `host_key`), ALGORITHM=INPLACE, LOCK=NONE', $m->swapUniqueSql());

        // Spec 368d release review: on MySQL down() is explicit online statements (never a table copy), in this order.
        $this->assertSame([
            'ALTER TABLE `page_jnt_mappings` DROP INDEX `page_jnt_mappings_page_company_unique`, ADD UNIQUE `page_jnt_mappings_page_unique` (`page`), ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `page_jnt_mappings` DROP COLUMN `host_key`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `page_sender_mappings` DROP COLUMN `host_scope`, ALGORITHM=INPLACE, LOCK=NONE',
            'ALTER TABLE `page_jnt_mappings` DROP COLUMN `host_scope`, ALGORITHM=INPLACE, LOCK=NONE',
        ], $m->downSql());

        $m->up(); // done already: nothing
        $m->down();
        $this->assertFalse(Schema::hasColumn('page_jnt_mappings', 'host_scope'));
        $this->assertFalse(Schema::hasColumn('page_sender_mappings', 'host_scope'));
        $m->up();
        $m->up();
        $this->assertTrue(Schema::hasColumn('page_sender_mappings', 'host_scope'));

        // The server's own rows (NULL) stay unique per page; another company may use the same page name once.
        $row = fn (?string $host) => DB::table('page_jnt_mappings')->insert(['page' => 'TELE Ana', 'host_scope' => $host, 'created_at' => now(), 'updated_at' => now()]);
        $row(null);
        $row('incepxion');
        foreach ([null, 'incepxion'] as $host) {
            try {
                $row($host);
                $this->fail('a second TELE Ana row of the same company was saved');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- Q3 ----

    public function test_S_368d_C1b_one_company_delete_all_also_empties_the_order_company_rows(): void
    {
        $this->signIn('likha');
        $this->stamp($this->macro('Shop L'), 'likha', 'P1');
        $this->assertSame(1, DB::table(OrderPages::TABLE)->count());
        OrderPages::hasTable();
        $this->assertNull(OrderPages::deleteAll());
        $this->assertSame([0, 0], [DB::table('macro_output')->count(), DB::table(OrderPages::TABLE)->count()]);

        // A new order on the reused id gets its own row, not the old one's.
        $id = $this->macro('Shop L');
        $this->assertSame(0, DB::table(OrderPages::TABLE)->where('macro_output_id', $id)->count());
    }

    // ---- Q5 ----

    public function test_S_368d_C1c_one_companys_macro_import_does_not_block_the_other(): void
    {
        $this->twoCompanies();
        Bus::fake([ImportMacroFromGoogleSheet::class]);
        $starter = new MacroImportStarter();
        $starter->lockWait = 0;

        $likha = $this->signIn('likha');
        $run = MacroImportRun::create(['started_by' => $likha->id, 'status' => 'running', 'total_settings' => 1]);
        $this->assertSame([false, $run->id], [($r = $starter->start($likha->id, null))['started'], $r['run']?->id]); // its own run blocks it

        $inc = $this->signIn('incepxion');
        $held = Cache::lock('import-start:macro', 30); // likha's start in progress: today's lock name
        $this->assertTrue($held->get());
        $started = $starter->start($inc->id, null);
        $this->assertTrue($started['started']);
        $this->assertSame($inc->id, (int) $started['run']->started_by);
        $held->release();

        // incepxion's lock is its own name: held, its next start waits (and its running run blocks it too).
        MacroImportRun::query()->whereKey($started['run']->id)->update(['status' => 'done']);
        $own = Cache::lock('import-start:macro:incepxion', 30);
        $this->assertTrue($own->get());
        $this->assertSame([false, null], [($r = $starter->start($inc->id, null))['started'], $r['run']]);
        $own->release();
        Bus::assertDispatchedTimes(ImportMacroFromGoogleSheet::class, 1);
    }

    public function test_S_368d_C1c_one_company_keeps_todays_lock_name(): void
    {
        Bus::fake([ImportMacroFromGoogleSheet::class]);
        $starter = new MacroImportStarter();
        $starter->lockWait = 0;
        $user = $this->signIn('likha');
        $held = Cache::lock('import-start:macro', 30);
        $this->assertTrue($held->get());
        $this->assertFalse($starter->start($user->id, null)['started']);
        $held->release();
        $sql = $this->sqlOf(fn () => $this->assertTrue($starter->start($user->id, null)['started']));
        $this->assertTodaysSql($sql, 'macro import start');
    }
}
