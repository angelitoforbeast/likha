<?php

namespace Tests\Feature\Google391;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/Google391TestCase.php';

/** Spec 391: the migration adds two nullable columns (the pending one unique), reruns safely and rolls back. */
class GmailColumnsMigrationTest extends Google391TestCase
{
    private const PATH = 'database/migrations/2026_12_16_391000_add_google_email_columns_to_users.php';

    public function test_the_columns_are_nullable_the_pending_gmail_is_unique_and_rollback_removes_only_them(): void
    {
        $a = $this->person('likha', 'Marketing', 'a@example.test');
        $b = $this->person('likha', 'Marketing', 'b@example.test');
        $this->assertNull($this->row($a)->google_email);
        DB::table('users')->where('id', $a->id)->update(['google_pending_email' => 'same@gmail.com']);
        try {
            DB::table('users')->where('id', $b->id)->update(['google_pending_email' => 'same@gmail.com']);
            $this->fail('a second account with the same pending Gmail');
        } catch (\Illuminate\Database\QueryException) {
        }

        Artisan::call('migrate', ['--path' => [self::PATH], '--force' => true]); // already ran: nothing to do
        Artisan::call('migrate:rollback', ['--path' => [self::PATH], '--force' => true]);
        $this->assertFalse(Schema::hasColumn('users', 'google_email'));
        $this->assertFalse(Schema::hasColumn('users', 'google_pending_email'));
        $this->assertTrue(Schema::hasColumn('users', 'google_subject'));
        Artisan::call('migrate', ['--path' => [self::PATH], '--force' => true]);
        $this->assertTrue(Schema::hasColumn('users', 'google_pending_email'));
    }
}
