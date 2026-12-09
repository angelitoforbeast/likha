<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The whole life of one outgoing message on its chatbot_replies row: who sent it (old rows are the bot, through the
     * default), the Meta message ids, when Meta echoed, delivered and showed it as seen, when a button of it was tapped, and
     * the Meta error code of a failure.
     */
    private const COLUMNS = [
        'sender' => "VARCHAR(20) NOT NULL DEFAULT 'bot'",
        'message_ids' => 'JSON NULL',
        'echoed_at' => 'TIMESTAMP NULL',
        'delivered_at' => 'TIMESTAMP NULL',
        'seen_at' => 'TIMESTAMP NULL',
        'clicked_at' => 'TIMESTAMP NULL',
        'error_code' => 'INT UNSIGNED NULL',
    ];

    /**
     * One statement, ALGORITHM=INSTANT: the table has tens of millions of rows, so the columns are metadata only (one row
     * version for all seven). When the server cannot do it instantly the statement fails instead of copying the table.
     * No index and no UPDATE: the default gives the old rows their sender.
     */
    public function mysqlStatement(string $table, array $columns): string
    {
        $add = array_map(fn ($c) => 'ADD COLUMN `' . $c . '` ' . self::COLUMNS[$c], $columns);

        return 'ALTER TABLE `' . $table . '` ' . implode(', ', $add) . ', ALGORITHM=INSTANT';
    }

    public function up(): void
    {
        if (!Schema::hasTable('chatbot_replies')) return;
        // Only the missing columns: a run that stopped halfway finishes on the next run.
        $missing = array_values(array_filter(array_keys(self::COLUMNS), fn ($c) => !Schema::hasColumn('chatbot_replies', $c)));
        if (!$missing) return;
        if (DB::getDriverName() === 'mysql') {
            DB::statement($this->mysqlStatement(DB::getTablePrefix() . 'chatbot_replies', $missing));
            return;
        }
        Schema::table('chatbot_replies', function (Blueprint $table) use ($missing) {
            foreach ($missing as $c) {
                match ($c) {
                    'sender' => $table->string('sender', 20)->default('bot'),
                    'message_ids' => $table->json('message_ids')->nullable(),
                    'error_code' => $table->unsignedInteger('error_code')->nullable(),
                    default => $table->timestamp($c)->nullable(),
                };
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('chatbot_replies')) return;
        $present = array_values(array_filter(array_keys(self::COLUMNS), fn ($c) => Schema::hasColumn('chatbot_replies', $c)));
        if (!$present) return;
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `' . DB::getTablePrefix() . 'chatbot_replies` ' . implode(', ', array_map(fn ($c) => 'DROP COLUMN `' . $c . '`', $present)) . ', ALGORITHM=INSTANT');
            return;
        }
        Schema::table('chatbot_replies', fn (Blueprint $table) => $table->dropColumn($present));
    }
};
