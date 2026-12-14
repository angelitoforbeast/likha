<?php

namespace Tests\Feature\SiteIdentity;

use App\Services\SiteIdentity\People;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The last-CEO check under a race. The company's active CEO ids are read without a lock, then only those users rows
 * (and the target's) are locked by primary key, so no range or gap lock covers the users table. The target's role and
 * status are read again under that lock, so a promotion, demotion or deactivation committed just before the write
 * cannot leave the company with no active CEO. The race is simulated by making the other change when the write's
 * transaction begins (inside it, so a refusal rolls it back too: the tests check what the write did).
 */
class CeoRaceTest extends SiteIdentityTestCase
{
    /** Runs $change once, when the next transaction begins (the other request committing first). */
    private function onTransactionBegin(callable $change): void
    {
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $change) {
            if ($done) return;
            $done = true;
            $change();
        });
    }

    private function setRole(int $uid, string $role): void
    {
        DB::table('employee_profiles')->where('user_id', $uid)->update(['role' => $role]);
    }

    private function activeCeos(): int
    {
        return People::activeCeoIdsQuery('likha')->count();
    }

    public function test_a_deactivation_sees_a_promotion_committed_just_before_it(): void
    {
        $a = $this->person('likha', 'CEO');
        $b = $this->person('likha', 'Marketing');
        // B is made CEO and A stops being one, just before A's request deactivates B.
        $this->onTransactionBegin(function () use ($a, $b) {
            $this->setRole($b->id, 'CEO');
            $this->setRole($a->id, 'Marketing');
        });

        $this->assertError($this->api('POST', "users/{$b->id}/deactivate", null, $a), 422, 'last_ceo');
        $this->assertSame(1, $this->activeCeos());
    }

    public function test_a_role_change_sees_a_promotion_committed_just_before_it(): void
    {
        $a = $this->person('likha', 'CEO');
        $b = $this->person('likha', 'Marketing');
        $this->onTransactionBegin(function () use ($a, $b) {
            $this->setRole($b->id, 'CEO');
            $this->setRole($a->id, 'Marketing');
        });

        $this->assertError($this->api('PATCH', "users/{$b->id}", ['role' => 'Data Encoder'], $a), 422, 'last_ceo');
        $this->assertSame(1, $this->activeCeos());
    }

    public function test_a_deactivation_sees_the_other_ceo_deactivated_just_before_it(): void
    {
        $a = $this->person('likha', 'CEO');
        $b = $this->person('likha', 'CEO');
        $this->onTransactionBegin(fn () => DB::table('employee_profiles')->where('user_id', $a->id)->update(['status' => 'Inactive']));

        $this->assertError($this->api('POST', "users/{$b->id}/deactivate", null, $a), 422, 'last_ceo');
        $this->assertNotSame('Inactive', DB::table('employee_profiles')->where('user_id', $b->id)->value('status'));
    }

    public function test_an_admin_is_refused_on_someone_made_ceo_just_before_the_write(): void
    {
        $admin = $this->person('likha', 'Admin');
        $this->person('likha', 'CEO');
        $b = $this->person('likha', 'Marketing');
        $this->onTransactionBegin(fn () => $this->setRole($b->id, 'CEO'));

        $this->assertError($this->api('POST', "users/{$b->id}/deactivate", null, $admin), 403, 'ceo_protected');
        $this->assertSame('Active', DB::table('employee_profiles')->where('user_id', $b->id)->value('status') ?? 'Active');
    }

    public function test_the_ceo_ids_are_read_without_a_lock_and_only_users_rows_are_locked_by_primary_key(): void
    {
        $read = People::activeCeoIdsQuery('likha');
        $this->assertNull($read->lock, 'the read of the CEO ids takes no lock');

        $lock = People::lockUsersQuery([7, 3, 5]);
        $sql = strtolower((new MySqlGrammar(DB::connection()))->compileSelect($lock));
        $this->assertSame('select `id` from `users` where `id` in (?, ?, ?) order by `id` asc for update', $sql);
    }

    public function test_a_deactivation_locks_the_target_and_the_active_ceos_only(): void
    {
        $a = $this->person('likha', 'CEO');
        $b = $this->person('likha', 'CEO');
        $this->person('likha', 'Marketing');
        $this->person('incepxion', 'CEO');
        $locked = [];
        DB::listen(function ($q) use (&$locked) {
            if (preg_match('/^select "id" from "users" where "id" in/', $q->sql)) $locked[] = array_map('intval', $q->bindings);
        });

        $this->api('POST', "users/{$b->id}/deactivate", null, $a)->assertOk();

        $this->assertSame([[min($a->id, $b->id), max($a->id, $b->id)]], $locked);
    }
}
