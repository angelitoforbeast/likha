<?php

namespace Tests\Feature\Company;

use App\Models\QueueManagerLog;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 368, owner's answer to Q4: the queue admin actions clear the whole shared queue (both companies), with a
 * warning first and one queue_manager_logs row per use (user, company, action, tables, rows deleted per queue, time).
 */
class QueueClearLogTest extends CompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--path' => [
            'database/migrations/0001_01_01_000002_create_jobs_table.php',
            'database/migrations/2026_08_02_000000_create_queue_manager_logs_table.php',
        ]]);
        Schema::create('employee_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('role')->nullable();
            $t->timestamps();
        });
        Schema::create('bulk_upload_runs', function (Blueprint $t) {
            $t->id();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->text('message')->nullable();
            $t->timestamps();
        });
        Schema::create('upload_logs_v2', function (Blueprint $t) {
            $t->id();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        $this->withoutMiddleware();
    }

    private function user(int $id, string $role, ?string $co = null): User
    {
        DB::table('users')->insert(['id' => $id, 'name' => 'User ' . $id, 'email' => "u{$id}@test"]);
        DB::table('employee_profiles')->insert(['user_id' => $id, 'role' => $role]);
        if ($co) $this->userOf($id, $co);

        return User::find($id);
    }

    private function jobs(string $queue, int $n, string $table = 'jobs'): void
    {
        for ($i = 0; $i < $n; $i++) {
            $table === 'jobs'
                ? DB::table('jobs')->insert(['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'available_at' => 0, 'created_at' => 0])
                : DB::table('failed_jobs')->insert(['uuid' => uniqid('', true), 'connection' => 'database', 'queue' => $queue, 'payload' => '{}', 'exception' => 'x']);
        }
    }

    public function test_clear_pending_writes_one_entry_with_the_count_per_queue_and_the_users_company(): void
    {
        $this->twoCompanies();
        $this->jobs('default', 3);
        $this->jobs('jnt-book', 2);
        $this->actingAs($this->user(7, 'Marketing - OIC', 'incepxion'));

        $this->postJson('/queue-manager/clear-pending', ['confirm' => 'YES_CLEAR_PENDING'])->assertOk()->assertJson(['cleared' => 5]);

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, QueueManagerLog::count());
        $log = QueueManagerLog::first();
        $this->assertSame(['clear_pending', 7, 'User 7'], [$log->action, $log->user_id, $log->user_name]);
        $this->assertSame('incepxion', $log->details['company']);
        $this->assertSame(['jobs'], $log->details['tables']);
        $this->assertSame(['jobs' => ['default' => 3, 'jnt-book' => 2]], $log->details['deleted']);
        $this->assertNotNull($log->created_at);
    }

    public function test_nuclear_reset_and_the_jnt_clear_count_both_tables(): void
    {
        $this->jobs('default', 2);
        $this->jobs('default', 4, 'failed_jobs');
        $this->actingAs($this->user(1, 'CEO'));
        $this->postJson('/queue-manager/nuclear-reset', ['confirm' => 'YES_NUCLEAR_RESET'])->assertOk();
        $this->jobs('jnt-print', 1);
        $this->postJson('/jnt_upload_v2/clear-queue', ['confirm' => 'YES_CLEAR_ALL'])->assertOk()->assertJson(['pending_cleared' => 1]);

        $logs = QueueManagerLog::orderBy('id')->get();
        $this->assertSame(['nuclear_reset', 'jnt_v2_clear_queue'], $logs->pluck('action')->all());
        $this->assertSame(['jobs' => ['default' => 2], 'failed_jobs' => ['default' => 4]], $logs[0]->details['deleted']);
        $this->assertSame(['jobs' => ['jnt-print' => 1], 'failed_jobs' => []], $logs[1]->details['deleted']);
        $this->assertSame('likha', $logs[1]->details['company']);
    }

    public function test_a_failed_clear_is_logged_with_the_error_class_only(): void
    {
        Schema::drop('failed_jobs');
        $this->actingAs($this->user(1, 'CEO'));
        $this->postJson('/queue-manager/clear-failed', ['confirm' => 'YES_CLEAR_FAILED'])->assertStatus(500);

        $log = QueueManagerLog::sole();
        $this->assertSame(false, $log->details['ok']);
        $this->assertSame(\Illuminate\Database\QueryException::class, $log->details['error']);
        $this->assertSame(['company', 'ok', 'tables', 'error'], array_keys($log->details));
    }

    public function test_a_user_without_access_still_cannot_clear(): void
    {
        $this->jobs('default', 1);
        $this->actingAs($this->user(9, 'Encoder'));
        $this->postJson('/queue-manager/clear-pending', ['confirm' => 'YES_CLEAR_PENDING'])->assertNotFound();
        $this->actingAs($this->user(10, 'Marketing - OIC'));
        $this->postJson('/queue-manager/nuclear-reset', ['confirm' => 'YES_NUCLEAR_RESET'])->assertNotFound();
        $this->postJson('/jnt_upload_v2/clear-queue', ['confirm' => 'YES_CLEAR_ALL'])->assertNotFound();

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(0, QueueManagerLog::count());
    }

    public function test_the_warning_is_shown_before_each_clear(): void
    {
        $this->assertSame('This clears the whole queue for both companies.', QueueManagerLog::WARNING);
        $src = file_get_contents(resource_path('views/queue_manager/index.blade.php'));
        foreach (['btnClearPending', 'btnClearFailed', 'btnNuclear'] as $button) {
            $handler = substr($src, strpos($src, "getElementById('{$button}')"), 900);
            $before = substr($handler, 0, strpos($handler, "postAction"));
            $this->assertStringContainsString("{{ \App\Models\QueueManagerLog::WARNING }}", $before, $button);
            $this->assertStringContainsString("confirm(", $before, $button);
        }
        $this->assertSame(QueueManagerLog::WARNING, trim(\Illuminate\Support\Facades\Blade::render('{{ \App\Models\QueueManagerLog::WARNING }}')));
    }
}
