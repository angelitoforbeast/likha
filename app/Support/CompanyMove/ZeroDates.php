<?php

namespace App\Support\CompanyMove;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Spec 372q: zero dates ('0000-00-00 00:00:00', or a zero month or day such as '2020-00-05') in the source's date,
 * datetime and timestamp columns. The move copies them exactly (the target session's sql_mode leaves out NO_ZERO_DATE and
 * NO_ZERO_IN_DATE: Context::allowZeroDates); `company:move --zero-dates` counts them per column before the move, read only.
 *
 * Each count is one statement under the source session's read cap (max_execution_time, 15 s): a count that runs past it
 * is skipped and reported, not retried.
 */
class ZeroDates
{
    public const TYPES = ['date', 'datetime', 'timestamp'];

    /** Set by tests: fn (Connection $db, string $table, string $column): int, in place of the count query. */
    public static ?\Closure $counter = null;

    /** 372q review: a table whose row estimate (information_schema) is above this is not scanned: "not counted (large)". */
    public static int $large = 2000000;

    /**
     * @param array<int, string> $tables
     * @return array<int, array{table: string, column: string, zero: ?int, skipped: false|'large'|'cap', rows?: int}> one entry per date column
     */
    public static function count(Context $ctx, array $tables): array
    {
        $src = $ctx->source();
        $out = [];
        foreach ($tables as $table) {
            if (!$src->getSchemaBuilder()->hasTable($table)) continue;
            $columns = self::columns($src, $table);
            if ($columns === []) continue;
            $rows = self::estimate($src, $table);
            foreach ($columns as $col) {
                if ($rows > self::$large) {
                    $out[] = ['table' => $table, 'column' => $col, 'zero' => null, 'skipped' => 'large', 'rows' => $rows];
                    continue;
                }
                try {
                    $n = self::$counter ? (self::$counter)($src, $table, $col) : self::countColumn($src, $table, $col);
                    $out[] = ['table' => $table, 'column' => $col, 'zero' => $n, 'skipped' => false];
                } catch (\Throwable $e) {
                    if (!Windows::isTimeout($e)) throw $e;
                    $out[] = ['table' => $table, 'column' => $col, 'zero' => null, 'skipped' => 'cap'];
                }
            }
        }

        return $out;
    }

    /** @return array<int, string> the table's date, datetime and timestamp columns */
    public static function columns(Connection $db, string $table): array
    {
        return collect($db->getSchemaBuilder()->getColumns($table))
            ->filter(fn ($c) => in_array(strtolower((string) ($c['type_name'] ?? '')), self::TYPES, true))
            ->pluck('name')->values()->all();
    }

    /** The table's row estimate: MySQL information_schema TABLE_ROWS (no scan); other drivers (tests) count. */
    private static function estimate(Connection $db, string $table): int
    {
        if (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return (int) ($db->selectOne('SELECT TABLE_ROWS AS v FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->v ?? 0);
        }

        return (int) $db->table($table)->count();
    }

    private static function countColumn(Connection $db, string $table, string $col): int
    {
        $mysql = in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
        if ($mysql) {
            $c = '`' . str_replace('`', '``', $col) . '`';
            $where = "MONTH($c) = 0 OR DAYOFMONTH($c) = 0";
        } else {
            $c = '"' . str_replace('"', '""', $col) . '"';
            $where = "substr($c, 6, 2) = '00' OR substr($c, 9, 2) = '00'";
        }
        $r = $db->table($table)->whereRaw("($where)")->count();
        if (!is_numeric($r)) throw new RuntimeException("$table.$col: no count");

        return (int) $r;
    }

    /** The lines `--zero-dates` prints: the columns with zero dates, then the skipped ones, then a total. */
    public static function lines(array $counts): array
    {
        $lines = [];
        $total = $cols = 0;
        foreach ($counts as $c) {
            if ($c['skipped']) continue;
            if ($c['zero'] > 0) {
                $lines[] = sprintf('%s.%s: %d zero date(s) (copied as they are)', $c['table'], $c['column'], $c['zero']);
                $total += $c['zero'];
                $cols++;
            }
        }
        foreach ($counts as $c) {
            if ($c['skipped'] === 'cap') $lines[] = sprintf('%s.%s: not counted (the count ran past the source read cap, company_move.source_read_ms)', $c['table'], $c['column']);
            if ($c['skipped'] === 'large') $lines[] = sprintf('%s.%s: not counted (large: about %d rows)', $c['table'], $c['column'], $c['rows']);
        }
        $skipped = count(array_filter($counts, fn ($c) => $c['skipped']));
        $lines[] = sprintf('Zero dates: %d in %d column(s); %d date column(s) checked, %d not counted.', $total, $cols, count($counts) - $skipped, $skipped);

        return $lines;
    }
}
