<?php

namespace Tests\Feature\Jnt;

use App\Http\Middleware\AllowedIpMiddleware;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Base of the spec 357 tests of /jnt_rts (sqlite in memory): a logged-in staff user, from_jnts with the columns the
 * page reads and the live submission_time index, and the spec 357 migration (rts_flags and its covering index).
 */
abstract class RtsTestCase extends TestCase
{
    public const MIGRATION = 'database/migrations/2026_12_06_357000_add_rts_cover_index_to_from_jnts.php';

    protected function setUp(): void
    {
        parent::setUp();

        // allowed_ip blocks non-CEO users on 127.0.0.1; that isn't what these tests are about.
        $this->withoutMiddleware(AllowedIpMiddleware::class);

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password');
            $t->rememberToken();
            $t->timestamps();
        });
        Schema::create('employee_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('name')->nullable();
            $t->string('employee_code')->nullable();
            $t->string('role')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('from_jnts', function (Blueprint $t) {
            $t->id();
            $t->dateTime('submission_time')->nullable()->index('idx_from_jnts_submission_time');
            $t->string('waybill_number')->nullable();
            foreach (['sender', 'item_name', 'cod', 'status', 'rts_reason'] as $c) $t->string($c)->nullable();
            $t->longText('status_logs')->nullable();
            $t->timestamps();
        });

        if ($this->runsMigration()) $this->migrate();

        $user = User::create(['name' => 'Marketing User', 'email' => 'marketing@example.test', 'password' => 'secret-password']);
        $user->employeeProfile()->update(['role' => 'Marketing']);
        $this->actingAs($user->fresh());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function runsMigration(): bool
    {
        return true;
    }

    protected function migrate(): void
    {
        Artisan::call('migrate', ['--path' => self::MIGRATION, '--force' => true]);
    }

    /** The migration object itself, to call up() and down() directly. */
    protected function migration(): object
    {
        return require base_path(self::MIGRATION);
    }

    protected function row(string $at, ?string $sender, ?string $item, ?string $cod, ?string $status, ?string $reason = null): void
    {
        DB::table('from_jnts')->insert([
            'submission_time' => $at, 'sender' => $sender, 'item_name' => $item, 'cod' => $cod,
            'status' => $status, 'rts_reason' => $reason, 'status_logs' => '[]',
        ]);
    }

    /** Every query run by $fn, as SQL. */
    protected function queriesOf(callable $fn): array
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
        $fn();

        return $sql;
    }
}
