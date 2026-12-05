<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One of our own tables as a table step's source (spec 355). Every name here comes from the CEO's allowlist and the table's
 * real columns (TableSettings), never from the step's text; every value is a bound parameter. A lookup is a search on the
 * first column of an index (never a full scan), at most MAX_ROWS rows by id, and on MySQL a SELECT stops after 15 s. Writes
 * touch one row by its id.
 */
class TableInternal
{
    public const MAX_ROWS = 100;
    public const QUERY_SECONDS = 15;
    /** Amendment 355-1: how long the Upsert's locked lookup waits for another write's lock (MySQL), then failed. */
    public const LOCK_SECONDS = 5;
    /** Amendment 355-1: "ignore case and extra spaces" needs at least this many letters or digits (the search is a prefix). */
    public const LOOSE_MIN = 3;
    public const NEAR = 'Too many near matches (over ' . self::MAX_ROWS . ' rows look alike): use the exact value';
    public const LOCKED = 'The row was locked by another write for ' . self::LOCK_SECONDS . ' s: nothing written, try again';

    public function __construct(private TableSettings $settings, private string $table)
    {
    }

    /**
     * The rows whose $column matches $value, in id order (oldest first): the newest MAX_ROWS (or oldest, for $oldest), and
     * the number found (MAX_ROWS + 1 = more).
     * @param array<int, string> $want the columns to read
     * @return array{rows: array<int, array{ref: string, values: array<string, string>}>, total: int}
     */
    public function find(string $column, string $value, bool $loose, array $want, bool $oldest, bool $lock = false): array
    {
        if ($loose && mb_strlen(str_replace(' ', '', TableStep::loose($value))) < self::LOOSE_MIN) {
            throw new TableStepFailed('"Ignore case and extra spaces" needs at least ' . self::LOOSE_MIN . ' letters or digits on our tables');
        }
        $select = array_values(array_unique(array_merge(['id', $column], $want)));
        $q = DB::table($this->table)->select($select);
        if ($loose) {
            // "Ignore case and extra spaces": the words in order, with anything between (escaped with !), from the first
            // letter on, so the index is still used; the exact rule is checked below.
            $words = preg_split('/\s+/u', TableStep::loose($value), -1, PREG_SPLIT_NO_EMPTY);
            $pattern = implode('%', array_map(fn ($w) => str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $w), $words)) . '%';
            $q->whereRaw(DB::getQueryGrammar()->wrap($column) . " LIKE ? ESCAPE '!'", [$pattern]);
        } else {
            $q->where($column, '=', $value);
        }
        if ($lock) $q->lockForUpdate();
        $rows = $this->bounded(fn () => $q->orderBy('id', $oldest ? 'asc' : 'desc')->limit(self::MAX_ROWS + 1)->get());

        $out = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            if (!TableStep::same((string) ($r[$column] ?? ''), $value, $loose)) continue;
            $out[] = ['ref' => (string) $r['id'], 'values' => array_map(fn ($v) => $v === null ? '' : (is_scalar($v) ? (string) $v : ''), $r)];
        }
        // Amendment 355-1: the search gave the most rows it takes and the exact check dropped some, so the real row may be
        // past them: never "no row" (nor an Upsert's insert) on a cut list.
        if (count($rows) > self::MAX_ROWS && count($out) < count($rows)) throw new TableStepFailed(self::NEAR);
        $total = count($out);
        $out = array_slice($out, 0, self::MAX_ROWS);
        if (!$oldest) $out = array_reverse($out);

        return ['rows' => $out, 'total' => $total];
    }

    /** @param array<string, array{text: string}> $values @return string the new row's id */
    public function insert(array $values): string
    {
        $row = $this->row($values, true);
        $columns = $this->settings->columns($this->table);
        foreach (['created_at', 'updated_at'] as $t) if (in_array($t, $columns, true)) $row[$t] = now();

        return (string) $this->write(fn () => DB::table($this->table)->insertGetId($row));
    }

    /** @param array<string, array{text: string}> $values */
    public function update(string $ref, array $values): void
    {
        $row = $this->row($values, false);
        if (in_array('updated_at', $this->settings->columns($this->table), true)) $row['updated_at'] = now();
        $this->write(function () use ($ref, $row) {
            $n = DB::table($this->table)->where('id', (int) $ref)->update($row);
            if ($n === 0 && !DB::table($this->table)->where('id', (int) $ref)->exists()) throw new TableStepFailed('Row ' . $ref . ' is gone (deleted while the step ran)');
        });
    }

    /**
     * Upsert as one transaction: the row is found under a lock, then updated (with $values['update']), or inserted (with
     * $values['insert']). A failure rolls the whole of it back. @return array{0: string, 1: string} result, row
     */
    public function upsert(string $column, string $value, bool $loose, string $pick, array $values, \Closure $choose): array
    {
        if ($loose) throw new TableStepFailed('Upsert on our tables matches exactly only');
        // Amendment 355-1: on MySQL the locked lookup waits at most LOCK_SECONDS for another write, then failed; the session's
        // own wait is put back after.
        $mysql = in_array($this->driver(), ['mysql', 'mariadb'], true);
        $before = $mysql ? $this->scalar('SELECT @@SESSION.innodb_lock_wait_timeout') : null;
        try {
            if ($mysql) $this->statement('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_SECONDS);

            return DB::transaction(function () use ($column, $value, $loose, $pick, $values, $choose) {
                $found = $this->find($column, $value, $loose, [], $pick === 'oldest', true);
                if ($found['total'] === 0) return ['inserted', $this->insert($values['insert'])];
                $row = $choose($found);
                if ($values['update']) $this->update($row['ref'], $values['update']);

                return ['updated', $row['ref']];
            });
        } catch (TableStepFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            if (self::lockWait($e)) throw new TableStepFailed(self::LOCKED);
            throw $e;
        } finally {
            if ($mysql && is_numeric($before)) {
                try {
                    $this->statement('SET SESSION innodb_lock_wait_timeout = ' . (int) $before);
                } catch (Throwable) {
                }
            }
        }
    }

    /** A MySQL lock wait timeout (1205). */
    public static function lockWait(Throwable $e): bool
    {
        for ($x = $e; $x; $x = $x->getPrevious()) {
            if (stripos($x->getMessage(), 'Lock wait timeout') !== false || (property_exists($x, 'errorInfo') && (int) ($x->errorInfo[1] ?? 0) === 1205)) return true;
        }

        return false;
    }

    protected function driver(): string
    {
        return DB::getDriverName();
    }

    protected function statement(string $sql): void
    {
        DB::statement($sql);
    }

    protected function scalar(string $sql): mixed
    {
        return DB::scalar($sql);
    }

    /** The values to write: text cut to the column's length, and blank text as NULL (a date or number column takes no ''). */
    private function row(array $values, bool $insert): array
    {
        $out = [];
        foreach ($values as $column => $v) {
            $text = (string) $v['text'];
            $max = $this->settings->maxLength($this->table, $column);
            if ($max !== null) $text = mb_substr($text, 0, $max);
            $out[$column] = $text === '' ? null : $text;
        }

        return $out;
    }

    /** A SELECT with the 15 s cap on MySQL (session max_execution_time, put back after). */
    private function bounded(\Closure $read): \Illuminate\Support\Collection
    {
        $driver = $this->driver();
        $set = fn (string $v) => $this->statement($driver === 'mariadb' ? 'SET SESSION max_statement_time = ' . $v : 'SET SESSION max_execution_time = ' . $v);
        $capped = in_array($driver, ['mysql', 'mariadb'], true);
        try {
            if ($capped) $set($driver === 'mariadb' ? (string) self::QUERY_SECONDS : (string) (self::QUERY_SECONDS * 1000));

            return $read();
        } catch (TableStepFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            if (self::lockWait($e)) throw new TableStepFailed(self::LOCKED);
            Log::warning('table step: read failed', ['table' => $this->table, 'error' => class_basename($e), 'code' => $e->getCode()]);
            throw new TableStepFailed(stripos($e->getMessage(), 'execution time') !== false ? 'The table took longer than ' . self::QUERY_SECONDS . ' s' : 'The table could not be read', true);
        } finally {
            if ($capped) {
                try {
                    $set('DEFAULT');
                } catch (Throwable) {
                }
            }
        }
    }

    private function write(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (TableStepFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            if (self::lockWait($e)) throw new TableStepFailed(self::LOCKED);
            // The database's message can hold the values: the class and code only.
            Log::warning('table step: write failed', ['table' => $this->table, 'error' => class_basename($e), 'code' => $e->getCode()]);
            throw new TableStepFailed('The table refused the row (a required column, a type or a length)');
        }
    }
}
