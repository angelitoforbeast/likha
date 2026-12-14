<?php

namespace Tests\Feature\SiteIdentity;

use Illuminate\Support\Facades\DB;

/**
 * The migration that clears every stored password copy (users.password_plain to NULL): in batches of 5,000 real ids
 * (a moved company's ids sit far above the others), the hashes untouched, safe to run again. Irreversible by design.
 */
class ClearPasswordCopiesTest extends SiteIdentityTestCase
{
    private const MIGRATION = 'database/migrations/2026_12_15_379200_clear_password_copies.php';

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    public function test_it_leaves_no_copy_and_does_not_touch_the_hashes_or_the_timestamps(): void
    {
        $a = $this->person('likha', 'Marketing', 'copy-a@example.test');
        $b = $this->person('incepxion', 'CEO', 'copy-b@example.test');
        DB::table('users')->where('id', $a->id)->update(['password_plain' => 'sealed-copy-a']);
        DB::table('users')->where('id', $b->id)->update(['password_plain' => 'sealed-copy-b']);
        $before = DB::table('users')->orderBy('id')->get(['id', 'password', 'updated_at', 'remember_token'])->all();

        $this->migrate();

        $this->assertSame(0, DB::table('users')->whereNotNull('password_plain')->count());
        $this->assertEquals($before, DB::table('users')->orderBy('id')->get(['id', 'password', 'updated_at', 'remember_token'])->all());
        $this->migrate(); // a second run changes nothing and does not fail
        $this->assertSame(0, DB::table('users')->whereNotNull('password_plain')->count());
    }

    public function test_it_clears_in_batches_of_at_most_5000_rows_over_real_ids(): void
    {
        $now = now();
        foreach (array_chunk(range(1, 12001), 1000) as $chunk) {
            DB::table('users')->insert(array_map(fn ($n) => ['name' => "U{$n}", 'email' => "u{$n}@batch.test", 'password' => 'x',
                'password_plain' => "copy-{$n}", 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
        // A moved company's id, far above the rest: no loop over an empty id range.
        DB::table('users')->insert(['id' => 1_000_000_123, 'name' => 'Moved', 'email' => 'moved@batch.test', 'password' => 'x',
            'password_plain' => 'copy-moved', 'created_at' => $now, 'updated_at' => $now]);

        $updates = [];
        DB::listen(function ($q) use (&$updates) {
            if (str_starts_with(strtolower($q->sql), 'update')) $updates[] = $q->bindings;
        });
        $this->migrate();

        $this->assertSame(0, DB::table('users')->whereNotNull('password_plain')->count());
        $this->assertGreaterThanOrEqual(3, count($updates));
        $this->assertLessThanOrEqual(4, count($updates), 'one update per batch of 5,000 ids, none for empty ranges');
        foreach ($updates as $b) {
            [$lo, $hi] = array_values(array_filter($b, 'is_int'));
            $this->assertLessThanOrEqual(5000, DB::table('users')->whereBetween('id', [$lo, $hi])->count(), 'each update covers at most 5,000 rows');
        }
    }

    public function test_a_person_still_signs_in_with_the_unchanged_password_after_it(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $m = $this->person('likha', 'CEO', 'still@example.test');
        DB::table('users')->where('id', $m->id)->update(['password_plain' => 'sealed-copy']);

        $this->migrate();

        $this->post('/login', ['email' => 'still@example.test', 'password' => self::PASSWORD])->assertRedirect('/');
        $this->assertAuthenticatedAs($m);
        \Illuminate\Support\Facades\Auth::logout();
        $this->signIn('still@example.test')->assertOk(); // and on the bot
    }

    public function test_down_restores_nothing(): void
    {
        $m = $this->person('likha', 'Marketing');
        DB::table('users')->where('id', $m->id)->update(['password_plain' => 'sealed-copy']);
        $this->migrate();
        (require base_path(self::MIGRATION))->down();
        $this->assertNull(DB::table('users')->where('id', $m->id)->value('password_plain'));
    }
}
