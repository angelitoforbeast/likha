<?php

use App\Support\PasswordCopy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 369: `users.password_plain` keeps its name but holds the password copy encrypted with the app key.
 *
 * up(): the column becomes `text` (an encrypted value is longer than 255), then every non-empty value that does not
 * already decrypt is encrypted. Running it twice changes nothing. Null and empty values stay as they are.
 *
 * down(): every value that decrypts goes back to readable text, so a code rollback shows the passwords again. A value
 * that does not decrypt (another key) is left as it is, and the column goes back to string(255) only when every value
 * fits, so nothing is ever cut.
 *
 * Values are never logged or printed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!$this->hasColumn()) {
            return;
        }

        Schema::table('users', function (Blueprint $t) {
            $t->text('password_plain')->nullable()->change();
        });

        $this->eachCopy(function (string $value) {
            return PasswordCopy::open($value) === null ? PasswordCopy::seal($value) : null;
        });
    }

    public function down(): void
    {
        if (!$this->hasColumn()) {
            return;
        }

        $this->eachCopy(fn (string $value) => PasswordCopy::open($value));

        $longest = (int) DB::table('users')->whereNotNull('password_plain')
            ->max(DB::raw('LENGTH(password_plain)'));
        if ($longest <= 255) {
            Schema::table('users', function (Blueprint $t) {
                $t->string('password_plain', 255)->nullable()->change();
            });
        }
    }

    private function hasColumn(): bool
    {
        return Schema::hasTable('users') && Schema::hasColumn('users', 'password_plain');
    }

    /** Calls $change with every non-empty value; a non-null return replaces the value. */
    private function eachCopy(callable $change): void
    {
        DB::table('users')
            ->select(['id', 'password_plain'])
            ->whereNotNull('password_plain')
            ->where('password_plain', '!=', '')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($change) {
                foreach ($rows as $row) {
                    $new = $change((string) $row->password_plain);
                    if ($new !== null) {
                        DB::table('users')->where('id', $row->id)->update(['password_plain' => $new]);
                    }
                }
            });
    }
};
