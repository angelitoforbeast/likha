<?php

namespace Tests\Feature\Jnt;

use App\Jobs\CreateJntOrder;
use App\Jobs\ProcessJntCreateOrdersBatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Spec 459: jnt_shipments.reason is varchar(80) on the live database (migration 2026_01_24_183709). A longer reason
 * (J&T's SENDER_NAME_NOT_FOUND text is about 112 characters) made the write throw, so the shipment showed no reason and
 * the run did not count it. Every write now keeps the first 80 characters. SQLite does not enforce a varchar length:
 * two triggers refuse a longer reason here, as MySQL strict mode does.
 */
class JntReasonLength459Test extends TestCase
{
    /** 32 characters, one of them multibyte: SENDER_NAME_NOT_FOUND for it and "1 x Soap" is 112 characters. */
    private const PAGE = 'Likha Piña Care Official Store 2';

    /** What the fake J&T answers to a create call: null books it, a string refuses it with that reason. */
    private ?string $refuse = null;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate', ['--path' => [
            'database/migrations/2026_01_24_183708_create_jnt_batch_runs_table.php',
            'database/migrations/2026_04_09_000001_create_jnt_accounts_table.php',
            'database/migrations/2026_04_09_000002_create_page_jnt_mappings_table.php',
            'database/migrations/2026_04_10_000003_create_app_settings_table.php',
        ]]);
        Schema::table('jnt_accounts', function (Blueprint $t) {
            $t->boolean('force_uppercase')->default(false);
            $t->boolean('use_item_sender_mapping')->default(false);
            $t->integer('pickup_days_offset')->default(0);
        });
        // macro_output and jnt_shipments come from legacy MySQL-only migrations: made here with the columns used.
        Schema::create('macro_output', function (Blueprint $t) {
            $t->id();
            foreach (['PAGE', 'page_name', 'FULL NAME', 'FULL_NAME', 'PHONE NUMBER', 'PHONE_NUMBER', 'ADDRESS', 'PROVINCE', 'CITY', 'BARANGAY', 'ITEM_NAME', 'COD', 'STATUS'] as $c) {
                $t->string($c)->nullable();
            }
            $t->dateTime('ts_date')->nullable();
            $t->timestamps();
        });
        Schema::create('jnt_shipments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('jnt_batch_run_id')->nullable();
            $t->unsignedBigInteger('macro_output_id')->nullable()->unique();
            $t->string('txlogisticid', 64)->nullable();
            $t->string('mailno', 64)->nullable();
            $t->string('sortingcode')->nullable();
            $t->string('sortingNo')->nullable();
            $t->boolean('success')->default(false);
            $t->string('reason', 80)->nullable(); // as live
            $t->json('request_payload')->nullable();
            $t->json('request_protocol')->nullable();
            $t->json('response_payload')->nullable();
            foreach (['receiver_name', 'receiver_phone', 'receiver_prov', 'receiver_city', 'receiver_area', 'receiver_address'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        foreach (['INSERT', 'UPDATE'] as $on) {
            DB::unprepared("CREATE TRIGGER jnt_reason_80_{$on} BEFORE {$on} ON jnt_shipments WHEN length(NEW.reason) > 80
                BEGIN SELECT RAISE(ABORT, 'Data too long for column reason'); END");
        }
        Schema::create('page_sender_mappings', function (Blueprint $t) {
            $t->id();
            $t->string('PAGE')->nullable();
            $t->string('SENDER_NAME')->nullable();
            $t->string('item_name')->nullable();
            $t->timestamps();
        });
        Schema::create('sender_addresses', function (Blueprint $t) {
            $t->id();
            foreach (['jnt_sender_phone', 'jnt_sender_prov', 'jnt_sender_city', 'jnt_sender_area', 'jnt_sender_address'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });

        config([
            'jnt.base_url' => 'https://jnt.test',
            'jnt.credentials' => ['eccompanyid' => 'EC-TEST', 'customerid' => 'CU-TEST', 'secret' => 'secret-test', 'api_key' => null],
        ]);
        $accountId = DB::table('jnt_accounts')->insertGetId(['label' => 'Test', 'eccompanyid' => 'EC-TEST', 'customerid' => 'CU-TEST']);
        DB::table('page_jnt_mappings')->insert(['page' => self::PAGE, 'jnt_account_id' => $accountId]);
        DB::table('sender_addresses')->insert(['jnt_sender_phone' => '09171234567', 'jnt_sender_prov' => 'METRO-MANILA',
            'jnt_sender_city' => 'TAGUIG', 'jnt_sender_area' => 'BAGUMBAYAN', 'jnt_sender_address' => '#20 1st Ave']);

        Http::fake(['jnt.test/*' => function (Request $req) {
            if (($req->data()['msg_type'] ?? '') === 'BILLQUERY') {
                return Http::response(['responseitems' => []]);
            }
            $tx = (string) (json_decode($req->data()['logistics_interface'] ?? '{}', true)['txlogisticid'] ?? '');

            return Http::response(['responseitems' => [$this->refuse === null
                ? ['success' => 'true', 'txlogisticid' => $tx, 'mailno' => 'JT'.substr($tx, -8)]
                : ['success' => 'false', 'txlogisticid' => $tx, 'reason' => $this->refuse]]]);
        }]);
    }

    private function macroRow(): int
    {
        return DB::table('macro_output')->insertGetId([
            'PAGE' => self::PAGE, 'page_name' => self::PAGE, 'FULL NAME' => 'Juan Dela Cruz', 'FULL_NAME' => 'Juan Dela Cruz',
            'PHONE NUMBER' => '09181234567', 'PHONE_NUMBER' => '09181234567', 'ADDRESS' => '12 Rizal St', 'PROVINCE' => 'METRO-MANILA',
            'CITY' => 'PASIG', 'BARANGAY' => 'KAPITOLYO', 'ITEM_NAME' => '1 x Soap', 'COD' => '499', 'STATUS' => 'PROCEED',
            'ts_date' => '2026-12-22 10:00:00', 'created_at' => '2026-12-22 10:00:00',
        ]);
    }

    private function run1(): int
    {
        return DB::table('jnt_batch_runs')->insertGetId([
            'filters' => json_encode(['date' => '2026-12-22', 'page' => self::PAGE]), 'total' => 1, 'processed' => 0,
            'success_count' => 0, 'fail_count' => 0, 'status' => 'running', 'started_at' => now(),
        ]);
    }

    private function shipment(): int
    {
        return DB::table('jnt_shipments')->insertGetId(['jnt_batch_run_id' => $this->run1(), 'macro_output_id' => $this->macroRow(), 'success' => 0]);
    }

    private function senderMapping(): void
    {
        DB::table('page_sender_mappings')->insert(['PAGE' => self::PAGE, 'SENDER_NAME' => 'LIKHA SENDER', 'item_name' => null]);
    }

    private function longReason(): string
    {
        return 'Receiver address does not match the barangay list of J&T for this province; check the city and the barangay again.';
    }

    public function test_459_2_a_112_character_sender_name_not_found_reason_is_kept_as_its_first_80_characters(): void
    {
        $id = $this->shipment(); // no page_sender_mappings row: SENDER_NAME_NOT_FOUND
        $full = "SENDER_NAME_NOT_FOUND: no page_sender_mappings entry for page='".self::PAGE."' item='1 x Soap'";
        $this->assertSame(112, mb_strlen($full));

        (new CreateJntOrder($id))->handle();

        $row = DB::table('jnt_shipments')->find($id);
        $this->assertSame(mb_substr($full, 0, 80), $row->reason);
        $this->assertSame(80, mb_strlen($row->reason));
        $this->assertSame(0, (int) $row->success);
        $run = DB::table('jnt_batch_runs')->first();
        $this->assertSame([1, 1, 'finished'], [(int) $run->processed, (int) $run->fail_count, $run->status], 'the run counts the failure');
    }

    public function test_459_2_a_long_reason_in_the_jnt_answer_is_kept_as_its_first_80_characters(): void
    {
        $this->senderMapping();
        $id = $this->shipment();
        $this->refuse = $this->longReason();
        $this->assertSame(114, mb_strlen($this->refuse));

        (new CreateJntOrder($id))->handle();

        $row = DB::table('jnt_shipments')->find($id);
        $this->assertSame(mb_substr($this->refuse, 0, 80), $row->reason);
        $this->assertSame(0, (int) $row->success);
        $this->assertNull($row->mailno);
        $run = DB::table('jnt_batch_runs')->first();
        $this->assertSame([1, 1], [(int) $run->processed, (int) $run->fail_count]);
    }

    public function test_459_2_the_batch_job_keeps_the_first_80_characters_of_a_long_jnt_reason(): void
    {
        $this->senderMapping();
        $runId = $this->run1();
        $mo = $this->macroRow();
        $this->refuse = $this->longReason();

        (new ProcessJntCreateOrdersBatch($runId, [$mo]))->handle();

        $row = DB::table('jnt_shipments')->where('macro_output_id', $mo)->first();
        $this->assertNotNull($row, 'the shipment row is written');
        $this->assertSame(mb_substr($this->refuse, 0, 80), $row->reason);
        $this->assertSame(0, (int) $row->success);
    }

    public function test_459_2_a_short_reason_and_no_reason_are_saved_unchanged(): void
    {
        $this->senderMapping();
        $id = $this->shipment();
        $this->refuse = 'Bad phone';

        (new CreateJntOrder($id))->handle();

        $this->assertSame('Bad phone', DB::table('jnt_shipments')->find($id)->reason);

        $this->refuse = null;
        DB::table('jnt_shipments')->where('id', $id)->update(['reason' => null]);
        $ok = $this->shipment();
        (new CreateJntOrder($ok))->handle();
        $row = DB::table('jnt_shipments')->find($ok);
        $this->assertNull($row->reason);
        $this->assertNotNull($row->mailno);
    }
}
