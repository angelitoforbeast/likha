<?php

namespace Tests\Feature\Company\Slice368cS3;

require_once __DIR__ . '/SliceS3TestCase.php';

use App\Models\AddressNote;
use App\Services\OrderEncode\Notes;
use Illuminate\Support\Facades\DB;

/** Spec 368c, D4 / open item 17: address notes are built from and read by one company only. */
class AddressNotesCompanyTest extends SliceS3TestCase
{
    private const KEY = 'lahug|cebu|cebu';

    protected function setUp(): void
    {
        parent::setUp();
        $this->twoCompanies();
    }

    /** Every note of the table, whatever the company: [host_scope, written_key, order_ids]. */
    private function allNotes(): array
    {
        return DB::table('address_notes')->orderBy('id')->get(['host_scope', 'written_key', 'order_ids'])
            ->map(fn ($n) => [$n->host_scope, $n->written_key, json_decode((string) $n->order_ids, true)])->all();
    }

    private function note(string $co, string $key, string $status = 'approved', string $city = 'CEBU-CITY'): int
    {
        [$brgy, $wcity, $prov] = explode('|', $key);

        return (int) DB::table('address_notes')->insertGetId([
            'written_key' => $key, 'written_brgy' => $brgy, 'written_city' => $wcity, 'written_province' => $prov,
            'province' => 'CEBU', 'city' => $city, 'barangay' => 'LAHUG', 'source' => 'staff_fix', 'status' => $status,
            'host_scope' => $co === 'likha' ? null : $co, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_S_368c_17_each_company_builds_its_notes_from_its_own_orders_only(): void
    {
        $l = $this->staffFixed(self::L);
        $i = $this->staffFixed(self::I);

        $this->artisan('order-encode:notes-build --days=3')->assertSuccessful();
        $this->assertSame([[null, self::KEY, [$l]]], $this->allNotes());

        $this->artisan('order-encode:notes-build --days=3 --company=incepxion')->assertSuccessful();
        $this->assertSame([[null, self::KEY, [$l]], ['incepxion', self::KEY, [$i]]], $this->allNotes());

        // Rerun-safe per company: the ledger of each company's own note.
        $this->artisan('order-encode:notes-build --days=3 --company=incepxion')->assertSuccessful();
        $this->artisan('order-encode:notes-build --days=3')->assertSuccessful();
        $this->assertSame(2, DB::table('address_notes')->count());
        $this->assertSame([1, 1], DB::table('address_notes')->orderBy('id')->pluck('seen')->map(fn ($n) => (int) $n)->all());
    }

    public function test_S_368c_17_astra_fixes_of_another_company_do_not_teach_this_company(): void
    {
        $i = $this->order(self::I, ['ts_date' => now('Asia/Manila')->toDateString(),
            'extracted_details' => "- Province: Cebu\n- City: Cebu City\n- Brgy: Lahug", 'PROVINCE' => 'CEBU', 'CITY' => 'CEBU-CITY', 'BARANGAY' => 'LAHUG']);
        DB::table('ai_checker_logs')->insert(['macro_output_id' => $i, 'outcome' => 'fixed', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('order-encode:notes-build --days=3')->expectsOutputToContain('orders read 0')->assertSuccessful();
        $this->assertSame([], $this->allNotes());

        $this->artisan('order-encode:notes-build --days=3 --company=incepxion')->expectsOutputToContain('orders read 1')->assertSuccessful();
        $this->assertSame([['incepxion', self::KEY, [$i]]], $this->allNotes());
    }

    public function test_S_368c_17_the_same_written_place_is_one_note_per_company(): void
    {
        $this->note('likha', self::KEY);
        $this->note('incepxion', self::KEY);

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->note('incepxion', self::KEY);
    }

    public function test_S_368c_17_the_encoder_reads_the_notes_of_the_orders_company(): void
    {
        $l = $this->note('likha', self::KEY, 'approved', 'CEBU-CITY');
        $i = $this->note('incepxion', self::KEY, 'approved', 'MANDAUE-CITY');
        $i2 = $this->note('incepxion', 'banilad|cebu|cebu', 'approved', 'MANDAUE-CITY');

        // Notes of an explicit company (the Runner passes the order's page company), whatever the current company is.
        $this->assertSame('CEBU-CITY', (new Notes('likha'))->exact(self::KEY)?->city);
        $this->assertSame('MANDAUE-CITY', (new Notes('incepxion'))->exact(self::KEY)?->city);
        $this->assertSame('MANDAUE-CITY', $this->as('likha', fn () => (new Notes('incepxion'))->exact(self::KEY)?->city));
        $this->assertSame('CEBU-CITY', $this->as('incepxion', fn () => (new Notes('likha'))->exact(self::KEY)?->city));
        // No company given: the current one.
        $this->assertSame('MANDAUE-CITY', $this->as('incepxion', fn () => (new Notes())->exact(self::KEY)?->city));
        $this->assertSame('CEBU-CITY', (new Notes())->exact(self::KEY)?->city);

        // The examples of the same written city or province: the company's own notes only.
        $ids = fn (Notes $n, string $key) => array_map(fn ($x) => (int) $x->id, $n->examples($key));
        $this->assertSame([$l], $ids(new Notes('likha'), 'basak|cebu|cebu'));
        $this->assertEqualsCanonicalizing([$i, $i2], $ids(new Notes('incepxion'), 'basak|cebu|cebu'));
    }

    public function test_S_368c_17_the_notes_screen_lists_and_reviews_only_the_users_company_notes(): void
    {
        $mine = $this->note('incepxion', self::KEY, 'pending');
        $theirs = $this->note('likha', self::KEY, 'pending');

        $res = $this->actingAs($this->userOf('incepxion'))->get('/order-encode/notes')->assertOk();
        $this->assertSame([$mine], collect($res->viewData('notes')->items())->pluck('id')->all());

        $user = $this->userOf('incepxion');
        $this->actingAs($user)->post("/order-encode/notes/{$theirs}/approve")->assertNotFound();
        $this->assertSame('pending', AddressNote::withoutGlobalScopes()->find($theirs)->status);
        $this->actingAs($user)->post("/order-encode/notes/{$mine}/approve")->assertRedirect();
        $this->assertSame('approved', AddressNote::withoutGlobalScopes()->find($mine)->status);
    }

    public function test_S_368c_17_the_scripted_review_approves_only_the_companys_notes(): void
    {
        $l = $this->note('likha', self::KEY, 'pending');
        $i = $this->note('incepxion', self::KEY, 'pending');

        $this->artisan('order-encode:notes-review --approve-where="source=staff_fix" --reviewer=ceo --company=incepxion')->assertSuccessful();

        $status = fn (int $id) => DB::table('address_notes')->where('id', $id)->value('status');
        $this->assertSame(['pending', 'approved'], [$status($l), $status($i)]);
    }
}
