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

    // ---- Item 3: a Marketing - OIC changes roles only within Marketing, Data Encoder - OIC and Data Encoder ----

    public function test_item3_a_marketing_oic_cannot_raise_anyone_to_marketing_oic_or_above(): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        $m = $this->person('likha', 'Marketing');
        foreach (['Marketing - OIC' => 'forbidden', 'Admin' => 'forbidden', 'CEO' => 'ceo_protected'] as $role => $code) {
            $this->assertError($this->api('PATCH', "users/{$m->id}", ['role' => $role], $oic), 403, $code);
            $this->assertSame('Marketing', DB::table('employee_profiles')->where('user_id', $m->id)->value('role'));
        }
    }

    public function test_item3_a_marketing_oic_moves_people_between_its_three_target_roles(): void
    {
        $oic = $this->person('likha', 'Marketing - OIC');
        $m = $this->person('likha', 'Marketing');
        $this->api('PATCH', "users/{$m->id}", ['role' => 'Data Encoder - OIC'], $oic)->assertOk()->assertJsonPath('user.role', 'Data Encoder - OIC');
        $this->api('PATCH', "users/{$m->id}", ['role' => 'Data Encoder'], $oic)->assertOk()->assertJsonPath('user.role', 'Data Encoder');
        $this->api('PATCH', "users/{$m->id}", ['role' => 'Marketing'], $oic)->assertOk()->assertJsonPath('user.role', 'Marketing');
    }
}
