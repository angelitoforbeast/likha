<?php

namespace App\Services\OrderEncode;

use Illuminate\Support\Facades\Schema;

/**
 * Spec 327, amendment 1: ang anyo ng macro_output_purchase_events, para sa migration nito at sa PurchaseEvents::ready(). Ang
 * table na kulang (hal. huminto ang migration bago ang lahat ng index) o iba ay hindi ginagamit. Basa lang: ang migration ang
 * nagdadagdag ng kulang na index, at walang nagbubura o gumagawa ulit ng table.
 * Ang susunod na pagbabago ng table ay sariling migration; ang naririto ay ang kailangan ng unang migration.
 */
class PurchaseEventsTable
{
    public const NAME = 'macro_output_purchase_events';

    /** column => [type sa MySQL, type sa SQLite, puwedeng null] */
    public const COLUMNS = [
        'macro_output_id' => ['bigint unsigned', 'integer', false],
        'page_id' => ['varchar(32)', 'varchar', false],
        'page_name' => ['varchar(255)', 'varchar', false],
        'value' => ['varchar(12)', 'varchar', true],
        'event_time' => ['int unsigned', 'integer', false],
        'state' => ['varchar(20)', 'varchar', false],
        'next_at' => ['int unsigned', 'integer', true],
        'attempts' => ['smallint unsigned', 'integer', false],
        'target' => ['varchar(16)', 'varchar', true],
        'http_status' => ['smallint unsigned', 'integer', true],
        'error_code' => ['varchar(40)', 'varchar', true],
        'meta_code' => ['int unsigned', 'integer', true],
        'meta_subcode' => ['int unsigned', 'integer', true],
        'failed_at' => ['int unsigned', 'integer', true],
        'again_at' => ['int unsigned', 'integer', true],
        'trial_at' => ['int unsigned', 'integer', true],
        'sent_at' => ['timestamp', 'datetime', true],
        'created_at' => ['timestamp', 'datetime', true],
        'updated_at' => ['timestamp', 'datetime', true],
    ];

    /**
     * Ang sweep (oras na; ang mga naka-pause ng page; ang mga pangalan; ang dagdag na job; ang mga subok), at ang panel (ang mga
     * bilang; ang mga failure).
     */
    public const INDEXES = [
        'macro_output_purchase_due_idx' => ['state', 'next_at'],
        'macro_output_purchase_page_idx' => ['state', 'page_id', 'macro_output_id'],
        'macro_output_purchase_name_idx' => ['state', 'page_name', 'macro_output_id'],
        'macro_output_purchase_again_idx' => ['again_at'],
        'macro_output_purchase_trial_idx' => ['trial_at', 'page_id'],
        'macro_output_purchase_count_idx' => ['state', 'event_time', 'failed_at'],
        'macro_output_purchase_failed_idx' => ['failed_at', 'page_id', 'error_code'],
    ];

    public static function complete(): bool
    {
        return Schema::hasTable(self::NAME) && self::problems() === [] && self::missingIndexes() === [] && self::orderProblems() === [];
    }

    /** Ang created_at ng order at ng event ay inihahambing ng database. Hindi ito inaayos ng migration: hindi ginagalaw ang macro_output. */
    private static function orderProblems(): array
    {
        $find = fn (string $table) => collect(Schema::getColumns($table))->firstWhere('name', 'created_at');

        return self::orderColumnProblems($find('macro_output'), $find(self::NAME), Schema::getConnection()->getDriverName());
    }

    /**
     * Dapat pareho ang uri at precision ng dalawang created_at (Schema::getColumns), at TIMESTAMP sa MySQL at MariaDB: ang DATETIME
     * ay hindi sumusunod sa time zone ng session, kaya mag-iiba ang dalawa kapag nagbago ito.
     * @return array<int, string>
     */
    public static function orderColumnProblems(?array $order, ?array $own, string $driver): array
    {
        $type = fn (?array $c) => strtolower(trim((string) ($c['type'] ?? '')));
        $out = [];
        if ($type($order) === '' || $type($order) !== $type($own)) $out[] = 'macro_output.created_at is ' . ($type($order) ?: 'missing') . ', not ' . ($type($own) ?: 'the type of the event');
        if (in_array($driver, ['mysql', 'mariadb'], true) && $type($order) !== 'timestamp') $out[] = 'macro_output.created_at must be timestamp';

        return $out;
    }

    /**
     * Ang hindi naaayos ng ulit na takbo ng migration: kulang o ibang column, ibang primary key (ito ang bantay na isang beses
     * lang naka-queue ang order), o index na may parehong pangalan pero ibang column.
     * @return array<int, string>
     */
    public static function problems(): array
    {
        $out = self::columnProblems(Schema::getColumns(self::NAME), Schema::getConnection()->getDriverName());
        $indexes = Schema::getIndexes(self::NAME);
        $primary = collect($indexes)->firstWhere('primary', true);
        if (($primary['columns'] ?? null) !== ['macro_output_id']) $out[] = 'the primary key is not (macro_output_id)';
        foreach ($indexes as $i) {
            $want = self::INDEXES[$i['name']] ?? null;
            if ($want !== null && ($i['columns'] !== $want || $i['unique'])) {
                $out[] = 'index ' . $i['name'] . ' is ' . ($i['unique'] ? 'unique and ' : '') . 'on (' . implode(', ', $i['columns']) . '), not (' . implode(', ', $want) . ')';
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    public static function missingIndexes(): array
    {
        return array_values(array_diff(array_keys(self::INDEXES), array_column(Schema::getIndexes(self::NAME), 'name')));
    }

    /**
     * Ang mga column (Schema::getColumns) na kulang o iba. Ang lapad ng int ng lumang MySQL at MariaDB ("int(10) unsigned") ay
     * hindi bahagi ng type. Sa ibang database (hal. Postgres) ang pangalan at null lang ang sinusuri.
     * @return array<int, string>
     */
    public static function columnProblems(array $columns, string $driver): array
    {
        $have = [];
        foreach ($columns as $c) $have[$c['name']] = $c;
        $which = ['mysql' => 0, 'mariadb' => 0, 'sqlite' => 1][$driver] ?? null;
        $out = [];
        foreach (self::COLUMNS as $name => $want) {
            if (!isset($have[$name])) {
                $out[] = 'column ' . $name . ' is missing';
                continue;
            }
            $type = preg_replace('/^((?:big|small|tiny)?int)\(\d+\)/', '$1', strtolower((string) $have[$name]['type']));
            if ($which !== null && $type !== $want[$which]) $out[] = 'column ' . $name . ' is ' . $type . ', not ' . $want[$which];
            if ((bool) $have[$name]['nullable'] !== $want[2] && $name !== 'macro_output_id') $out[] = 'column ' . $name . ($want[2] ? ' must allow null' : ' must not allow null');
        }

        return $out;
    }
}
