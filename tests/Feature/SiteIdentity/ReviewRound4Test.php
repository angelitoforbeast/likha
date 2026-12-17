<?php

namespace Tests\Feature\SiteIdentity;

use Illuminate\Support\Facades\DB;

/**
 * Spec 379 review round 4: the fixes after the code review, one group per item.
 */
class ReviewRound4Test extends SiteIdentityTestCase
{
    // ---- Item 4: one bcrypt per sign-in attempt, known email or not ----

    /** Counts every hash operation (make and check) the app does through the Hash facade. */
    private function countHashes(): object
    {
        $real = app('hash');
        $counter = new class($real) implements \Illuminate\Contracts\Hashing\Hasher {
            public int $ops = 0;
            public function __construct(private object $real) {}
            public function info($hashedValue) { return $this->real->info($hashedValue); }
            public function make($value, array $options = []) { $this->ops++; return $this->real->make($value, $options); }
            public function check($value, $hashedValue, array $options = []) { $this->ops++; return $this->real->check($value, $hashedValue, $options); }
            public function needsRehash($hashedValue, array $options = []) { return $this->real->needsRehash($hashedValue, $options); }
            public function __call($m, $a) { return $this->real->{$m}(...$a); }
        };
        \Illuminate\Support\Facades\Hash::swap($counter);

        return $counter;
    }

    public function test_item4_a_known_and_an_unknown_email_each_cost_exactly_one_hash_operation(): void
    {
        $p = $this->person('likha', 'CEO', 'known@example.test');
        $r = new \ReflectionClass(\App\Services\SiteIdentity\SignInCheck::class);
        if ($r->hasProperty('dummy')) $r->setStaticPropertyValue('dummy', null); // as on the first call of a worker
        $counter = $this->countHashes();

        foreach ([['nobody@example.test', 'whatever-1', 401], ['known@example.test', 'wrong-pass-1', 401], ['known@example.test', self::PASSWORD, 200]] as [$email, $pw, $status]) {
            $counter->ops = 0;
            $this->signIn($email, $pw)->assertStatus($status);
            $this->assertSame(1, $counter->ops, "one hash operation for {$email} ({$status})");
        }
    }

    public function test_item4_the_unknown_email_hash_is_a_fixed_constant_at_the_configured_cost(): void
    {
        $hash = \App\Services\SiteIdentity\SignInCheck::dummyHash();
        $this->assertSame($hash, \App\Services\SiteIdentity\SignInCheck::dummyHash());
        $this->assertSame('bcrypt', password_get_info($hash)['algoName']);
        $this->assertSame((int) config('hashing.bcrypt.rounds'), password_get_info($hash)['options']['cost']);
        foreach (\App\Services\SiteIdentity\SignInCheck::DUMMY_HASHES as $cost => $h) {
            $this->assertSame($cost, password_get_info($h)['options']['cost']);
        }
        config(['hashing.bcrypt.rounds' => 12]);
        $this->assertSame(12, password_get_info(\App\Services\SiteIdentity\SignInCheck::dummyHash())['options']['cost']);
    }

    // ---- Item 5: the bot's address is not throttled below normal load ----

    public function test_item5_150_sign_ins_a_minute_from_different_client_ips_are_not_refused(): void
    {
        $this->person('likha', 'CEO', 'busy@example.test');
        for ($n = 1; $n <= 150; $n++) {
            $this->signIn('busy@example.test', self::PASSWORD, '198.51.100.' . $n)->assertOk();
        }
    }

    public function test_item5_actor_0_has_no_actor_bucket_the_email_and_client_ip_limits_cover_it(): void
    {
        for ($n = 1; $n <= 130; $n++) {
            $r = $this->signIn("nobody{$n}@example.test", 'wrong-pass', '198.51.100.' . ($n % 100 + 1));
            $this->assertSame(401, $r->getStatusCode(), "attempt {$n}");
        }
        // The per-email limit still holds.
        for ($n = 1; $n <= 10; $n++) $this->signIn('same@example.test', 'wrong-pass', '192.0.2.' . $n)->assertStatus(401);
        $this->assertError($this->signIn('same@example.test', 'wrong-pass', '192.0.2.200'), 429, 'too_many_attempts');
    }

    public function test_item5_a_signed_caller_actor_still_has_its_bucket_and_the_address_limit_is_config(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $this->assertGreaterThanOrEqual(3000, (int) config('site_identity.signed_per_minute'));
        for ($n = 1; $n <= \App\Http\Middleware\SiteIdentityGuard::ACTOR_PER_MINUTE; $n++) $this->api('GET', 'roles', null, $ceo)->assertOk();
        $this->assertError($this->api('GET', 'roles', null, $ceo), 429, 'slow_down');

        config(['site_identity.signed_per_minute' => 5]);
        $other = $this->person('likha', 'Marketing Staff 1');
        \Illuminate\Support\Facades\RateLimiter::clear('site-identity:addr:signed:' . sha1(self::BOT_ADDR));
        for ($n = 1; $n <= 5; $n++) $this->api('GET', 'roles', null, $other)->assertOk();
        $this->assertError($this->api('GET', 'roles', null, $other), 429, 'slow_down');
    }

    public function test_item5_unsigned_calls_from_one_address_are_still_capped(): void
    {
        $limit = (int) config('site_identity.unsigned_per_minute');
        $this->assertSame(300, $limit);
        $bad = ['signature' => 'v1=' . str_repeat('0', 64), 'server' => ['REMOTE_ADDR' => '10.9.9.9']];
        for ($n = 1; $n <= $limit; $n++) $this->api('GET', 'roles', null, 0, $bad)->assertStatus(401);
        $this->assertError($this->api('GET', 'roles', null, 0, $bad), 429, 'slow_down');
        // Another address is not affected.
        $this->assertError($this->api('GET', 'roles', null, 0, ['signature' => 'v1=' . str_repeat('0', 64)]), 401, 'unauthorized');
    }

    // ---- Item 6: a chart never grows past what its app_settings row holds ----

    /** A stored chart of long-titled boxes just under the byte limit. */
    private function nearlyFullChart(string $co): array
    {
        $boxes = [];
        $n = 0;
        do {
            $n++;
            $boxes[] = ['id' => sprintf('%012x', $n), 'title' => str_repeat('ñ', 79) . 'x', 'parent_id' => null, 'user_id' => null];
            $size = strlen(json_encode(['v' => 1, 'boxes' => $boxes, 'adds' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } while ($size < \App\Support\OrgChart\OrgChart::MAX_BYTES - 400);
        DB::table('app_settings')->insert(['key' => "company.{$co}.org_chart", 'value' => json_encode(['v' => 1, 'boxes' => $boxes, 'adds' => []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => now(), 'updated_at' => now()]);

        return $boxes;
    }

    public function test_item6_a_change_that_would_pass_60000_bytes_is_422_chart_too_large_and_nothing_is_stored(): void
    {
        $this->assertSame(60000, \App\Support\OrgChart\OrgChart::MAX_BYTES);
        $ceo = $this->person('likha', 'CEO');
        $boxes = $this->nearlyFullChart('likha');
        $this->assertLessThan(\App\Support\OrgChart\OrgChart::MAX_BOXES, count($boxes), 'the bytes run out before the box count');
        $before = DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value');

        $long = str_repeat('ñ', 80);
        $this->api('POST', 'chart/boxes', ['title' => $long, 'parent_id' => null, 'add_key' => str_repeat('a', 32), 'version' => 0], $ceo)->assertOk();
        $j = $this->assertError($this->api('POST', 'chart/boxes', ['title' => $long, 'parent_id' => null, 'add_key' => str_repeat('b', 32), 'version' => 1], $ceo), 422, 'chart_too_large');
        $this->assertSame(\App\Support\OrgChart\OrgChart::TOO_LARGE, $j['message']);
        $stored = DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value');
        $this->assertLessThanOrEqual(\App\Support\OrgChart\OrgChart::MAX_BYTES, strlen($stored));
        $this->assertNotSame($before, $stored, 'the first add (under the limit) was stored');
        $this->assertSame('1', DB::table('app_settings')->where('key', 'company.likha.org_chart_version')->value('value'));

        // The page says the same.
        $this->withoutMiddleware(\App\Http\Middleware\AllowedIpMiddleware::class);
        $this->actingAs($ceo)->postJson('/org-chart/boxes', ['title' => $long, 'parent_id' => null, 'add_key' => str_repeat('c', 32), 'version' => 1])
            ->assertStatus(422)->assertJson(['error' => 'chart_too_large']);
    }

    public function test_item6_an_import_past_60000_bytes_is_refused(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $boxes = [];
        for ($n = 1; $n <= 400; $n++) $boxes[] = ['id' => sprintf('%012x', $n), 'title' => str_repeat('ñ', 80), 'parent_id' => null, 'user_id' => null];
        $this->assertError($this->api('PUT', 'chart', ['mode' => 'import', 'version' => 0, 'chart' => ['v' => 1, 'boxes' => $boxes]], $ceo), 422, 'chart_too_large');
        $this->assertNull(DB::table('app_settings')->where('key', 'company.likha.org_chart')->value('value'));
    }

    // ---- Item 7: the last-CEO check reads the company's active CEOs locked, inside the write's transaction ----

    /** The transaction level of every query that reads the active CEOs, while $call runs. */
    private function ceoReadLevels(callable $call): array
    {
        $base = DB::transactionLevel();
        $levels = [];
        DB::listen(function ($q) use (&$levels, $base) {
            // Spec 385: the read counts the CEOs and the Owner (bound: IN (?, ?) with 'owner', 'ceo').
            if (str_contains(strtolower($q->sql), 'lower(trim(ep.role)) in (?, ?)') && in_array('ceo', $q->bindings, true)) $levels[] = DB::transactionLevel() - $base;
        });
        $call();

        return $levels;
    }

    public function test_item7_deactivate_and_demote_read_the_active_ceos_inside_the_transaction(): void
    {
        $a = $this->person('likha', 'CEO');
        $b = $this->person('likha', 'CEO');
        $levels = $this->ceoReadLevels(fn () => $this->api('POST', "users/{$b->id}/deactivate", null, $a)->assertOk());
        $this->assertNotSame([], $levels);
        $this->assertGreaterThanOrEqual(1, min($levels), 'the CEO read runs inside the deactivation transaction');
        $this->assertError($this->api('POST', "users/{$a->id}/deactivate", null, $a), 422, 'last_ceo');

        $c = $this->person('likha', 'CEO');
        $levels = $this->ceoReadLevels(fn () => $this->api('PATCH', "users/{$c->id}", ['role' => 'Marketing Staff 1'], $a)->assertOk());
        $this->assertGreaterThanOrEqual(1, min($levels), 'the CEO read runs inside the role change transaction');
        $this->assertError($this->api('PATCH', "users/{$a->id}", ['role' => 'Marketing Staff 1'], $a), 422, 'last_ceo');
    }

    /** The lock is taken by primary key inside the transaction, the actor's own row included (details in CeoRaceTest). */
    public function test_item7_the_ceo_rows_are_locked_inside_the_transaction_the_actors_own_included(): void
    {
        $a = $this->person('likha', 'CEO');
        $b = $this->person('likha', 'CEO');
        $base = DB::transactionLevel();
        $locks = [];
        DB::listen(function ($q) use (&$locks, $base) {
            if (preg_match('/^select "id" from "users" where "id" in/', $q->sql)) $locks[] = [DB::transactionLevel() - $base, array_map('intval', $q->bindings)];
        });

        $this->api('POST', "users/{$b->id}/deactivate", null, $a)->assertOk();

        $this->assertCount(1, $locks);
        $this->assertGreaterThanOrEqual(1, $locks[0][0]);
        $this->assertContains($a->id, $locks[0][1], 'the actor\'s own row is locked too, not only the others');
    }

    // ---- Item 8: deactivation deletes the person's sessions and clears the remember token ----

    public function test_item8_api_deactivation_deletes_the_sessions_and_clears_the_remember_token(): void
    {
        config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'sessions']);
        $ceo = $this->person('likha', 'CEO');
        $m = $this->person('likha', 'Marketing Staff 1');
        DB::table('users')->where('id', $m->id)->update(['remember_token' => 'remember-me-379']);
        foreach ([[$m->id, 'sess-m-1'], [$m->id, 'sess-m-2'], [$ceo->id, 'sess-ceo']] as [$uid, $sid]) {
            DB::table('sessions')->insert(['id' => $sid, 'user_id' => $uid, 'ip_address' => null, 'user_agent' => null, 'payload' => '', 'last_activity' => time()]);
        }

        $this->api('POST', "users/{$m->id}/deactivate", null, $ceo)->assertOk()->assertJsonPath('user.active', false);

        $this->assertNull(DB::table('users')->where('id', $m->id)->value('remember_token'));
        $this->assertSame([], DB::table('sessions')->where('user_id', $m->id)->pluck('id')->all());
        $this->assertSame(['sess-ceo'], DB::table('sessions')->where('user_id', $ceo->id)->pluck('id')->all());
    }

    // ---- Item 9: the missing cases ----

    public function test_item9_an_admin_cannot_reactivate_a_ceo_and_a_ceo_can(): void
    {
        $ceo = $this->person('likha', 'CEO');
        $gone = $this->person('likha', 'CEO', status: 'Inactive');
        $admin = $this->person('likha', 'Admin');

        $this->assertError($this->api('POST', "users/{$gone->id}/reactivate", null, $admin), 403, 'ceo_protected');
        $this->assertSame('Inactive', DB::table('employee_profiles')->where('user_id', $gone->id)->value('status'));

        $this->api('POST', "users/{$gone->id}/reactivate", null, $ceo)->assertOk()->assertJsonPath('user.active', true);
    }

    public function test_item9_a_marketing_oic_cannot_reactivate_an_admin_or_a_peer_oic(): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        foreach (['Admin', 'Marketing - OIC'] as $role) {
            $p = $this->person('likha', $role, status: 'Inactive');
            $this->assertError($this->api('POST', "users/{$p->id}/reactivate", null, $oic), 403, 'forbidden');
            $this->assertSame('Inactive', DB::table('employee_profiles')->where('user_id', $p->id)->value('status'));
        }
    }

    // ---- Item 3: a Marketing - OIC never raises anyone to its own rank or above ----
    // Spec 419 amendment 3 replaced the rest: a role change by anyone but the Owner, the CEO and an Admin follows the
    // branch rule (people below their box, roles of their department ranked below their own; tests/Feature/AssignRoles419).

    public function test_item3_a_marketing_oic_cannot_raise_anyone_to_marketing_oic_or_above(): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        $m = $this->person('likha', 'Marketing Staff 1');
        foreach (['Marketing - OIC', 'Admin', 'CEO'] as $role) {
            $this->assertError($this->api('PATCH', "users/{$m->id}", ['role' => $role], $oic), 403, 'forbidden');
            $this->assertSame('Marketing Staff 1', DB::table('employee_profiles')->where('user_id', $m->id)->value('role'));
        }
    }

    public function test_item3_spec_419_3_a_marketing_oic_outside_the_chart_changes_no_role(): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        $m = $this->person('likha', 'Marketing Staff 1');
        foreach (['Data Encoder - OIC', 'Data Encoder', 'Marketing Staff 2'] as $role) {
            $this->assertError($this->api('PATCH', "users/{$m->id}", ['role' => $role], $oic), 403, 'forbidden');
        }
        $this->assertSame('Marketing Staff 1', DB::table('employee_profiles')->where('user_id', $m->id)->value('role'));
        // Its name and email changes are as before (spec 379).
        $this->api('PATCH', "users/{$m->id}", ['name' => 'Renamed Staff'], $oic)->assertOk()->assertJsonPath('user.name', 'Renamed Staff');
    }
}
