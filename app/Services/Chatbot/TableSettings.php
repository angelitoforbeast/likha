<?php

namespace App\Services\Chatbot;

use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The CEO's allowlist of the flow's table steps (spec 355), as page_settings rows of the reserved page "_all", provider
 * table_steps (the Page | Key | Value precedent, so every change keeps a history row):
 * - table.<name>: JSON {read: [columns], write: [columns]}: one of our own tables on this site, and per column whether a step
 *   may read it and whether it may write it;
 * - api_hosts: JSON [hosts]: the hosts of our own systems' APIs the CEO trusts (an internal API source must use one).
 * Default deny: a table with no row, an empty or broken row, a column that is not in the table, or one of NEVER_TABLES /
 * NEVER_COLUMN allows nothing. The only exception is SEED: the two tables the owner named, read only, until the CEO saves
 * that table once (then the saved row wins, even when it allows nothing).
 * Each site reads only its own database: the table list is the current schema's, and a name is plain [a-z0-9_].
 */
class TableSettings
{
    public const PAGE = ChatblastSetupCheck::ALL_PAGE;
    public const PROVIDER = 'table_steps';
    public const TABLE_NAME = '/^[a-z][a-z0-9_]{0,63}$/D';
    public const MAX_HOSTS = 20;
    /**
     * The first allowlist (the owner, 2026-12-05; amendment 355-1): read only, only the columns the owner named (waybill,
     * status, name, items; J&T: waybill, status, status time). No id, phone or address: the CEO adds more on the screen.
     */
    public const SEED = [
        'macro_output' => ['read' => ['waybill', 'STATUS', 'FULL NAME', 'ITEM'], 'write' => []],
        'from_jnts' => ['read' => ['waybill_number', 'status', 'signingtime'], 'write' => []],
    ];
    /** Tables a step can never use, whatever the setting says: logins, sessions, settings with keys, the queue and cache. */
    public const NEVER_TABLES = ['users', 'page_settings', 'sessions', 'password_reset_tokens', 'password_resets', 'personal_access_tokens', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs', 'migrations', 'app_settings', 'chatbot_flows', 'chatbot_flow_versions', 'telescope_entries', 'telescope_entries_tags', 'telescope_monitoring'];
    /** Columns a step can never use (keys and logins), and columns it can never write (the row's own id and times). */
    public const NEVER_COLUMN = '/pass(word)?|secret|token|remember|api_?key|credential/i';
    public const NEVER_WRITE = ['id', 'created_at', 'updated_at'];
    private const SCHEMA_SECONDS = 600;

    public function __construct(private PageSettings $settings)
    {
    }

    // ---- reading (the run and the editor) ----

    /**
     * Every usable table: name => {read, write, lookup}. read and write are the allowed columns that the table really has,
     * in the table's order; lookup is the readable columns a step may search by (the first column of an index, so a lookup
     * is never a full scan).
     * @return array<string, array{read: array<int, string>, write: array<int, string>, lookup: array<int, string>}>
     */
    public function tables(): array
    {
        $saved = $this->saved();
        $out = [];
        foreach (array_unique(array_merge(array_keys(self::SEED), array_keys($saved))) as $table) {
            $rule = array_key_exists($table, $saved) ? $saved[$table] : self::SEED[$table];
            if ($rule === null || !$this->usableTable($table)) continue;
            $columns = $this->columns($table);
            $read = array_values(array_filter($columns, fn ($c) => in_array($c, $rule['read'], true) && !self::neverColumn($c)));
            $write = array_values(array_filter($columns, fn ($c) => in_array($c, $rule['write'], true) && !self::neverColumn($c) && !in_array($c, self::NEVER_WRITE, true)));
            if (!$read && !$write) continue;
            $leading = $this->leadingIndexColumns($table);
            $out[$table] = ['read' => $read, 'write' => $write, 'lookup' => array_values(array_filter($read, fn ($c) => in_array($c, $leading, true)))];
        }
        ksort($out);

        return $out;
    }

    /** The table's rule, or null when a step may not use it. */
    public function table(string $table): ?array
    {
        return $this->tables()[$table] ?? null;
    }

    /** @return array<int, string> the trusted internal API hosts (lowercase); [] when none or broken */
    public function apiHosts(): array
    {
        $raw = json_decode((string) $this->settings->get(\App\Support\Company::allPage(), self::PROVIDER, 'api_hosts'), true);
        if (!is_array($raw) || !array_is_list($raw)) return [];

        return array_values(array_unique(array_filter(array_map(fn ($h) => is_string($h) ? self::host($h) : '', $raw), fn ($h) => $h !== '')));
    }

    /** A host as the list keeps it: lowercase, no scheme, path or port; '' when it is not a plain host name. */
    public static function host(string $h): string
    {
        $h = strtolower(trim($h));
        if (preg_match('#^[a-z][a-z0-9+.-]*://#', $h)) $h = (string) parse_url($h, PHP_URL_HOST);

        return preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/D', $h) ? $h : '';
    }

    /**
     * The columns of one of this site's tables, in the table's order (cached 10 minutes); [] when it is not a table here.
     * @return array<int, string>
     */
    public function columns(string $table): array
    {
        if (!preg_match(self::TABLE_NAME, $table)) return [];

        return Cache::remember('table-steps:columns:' . $table, self::SCHEMA_SECONDS, fn () => Schema::hasTable($table) ? array_column(Schema::getColumns($table), 'name') : []);
    }

    /** The column's longest text, or null when the type has no length (text, numbers, dates). */
    public function maxLength(string $table, string $column): ?int
    {
        $types = Cache::remember('table-steps:types:' . $table, self::SCHEMA_SECONDS, fn () => Schema::hasTable($table)
            ? array_column(Schema::getColumns($table), 'type', 'name') : []);

        return preg_match('/^(var)?char\((\d+)\)/i', (string) ($types[$column] ?? ''), $m) ? (int) $m[2] : null;
    }

    /** @return array<int, string> the first column of every index of the table (cached 10 minutes) */
    public function leadingIndexColumns(string $table): array
    {
        if (!preg_match(self::TABLE_NAME, $table)) return [];

        return Cache::remember('table-steps:indexes:' . $table, self::SCHEMA_SECONDS, fn () => Schema::hasTable($table)
            ? array_values(array_unique(array_map(fn ($i) => (string) ($i['columns'][0] ?? ''), Schema::getIndexes($table)))) : []);
    }

    /**
     * The tables the CEO can pick: this site's own tables (the current schema only), minus NEVER_TABLES.
     * @return array<int, string>
     */
    public function tableListing(): array
    {
        $schema = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? DB::connection()->getDatabaseName() : null;
        try {
            $names = Schema::getTableListing($schema, false);
        } catch (Throwable $e) {
            report($e);
            $names = [];
        }

        return array_values(array_filter(array_unique($names), fn ($t) => is_string($t) && preg_match(self::TABLE_NAME, $t) && !in_array($t, self::NEVER_TABLES, true)));
    }

    public static function neverColumn(string $column): bool
    {
        return (bool) preg_match(self::NEVER_COLUMN, $column);
    }

    /**
     * A table a step may ever use: a plain name of this site, not in NEVER_TABLES, whose id is its primary key or a unique
     * index (amendment 355-1: a write touches exactly the one row with that id).
     */
    private function usableTable(string $table): bool
    {
        return preg_match(self::TABLE_NAME, $table) && !in_array($table, self::NEVER_TABLES, true) && $this->uniqueId($table);
    }

    /** Is id the table's primary key or a unique index of id alone? (cached 10 minutes) */
    public function uniqueId(string $table): bool
    {
        if (!preg_match(self::TABLE_NAME, $table)) return false;

        return (bool) Cache::remember('table-steps:unique-id:' . $table, self::SCHEMA_SECONDS, fn () => Schema::hasTable($table)
            && collect(Schema::getIndexes($table))->contains(fn ($i) => ($i['columns'] ?? []) === ['id'] && (!empty($i['primary']) || !empty($i['unique']))));
    }

    /**
     * The saved table rows: name => {read, write}, or null for a broken row (nothing allowed).
     * @return array<string, ?array{read: array<int, string>, write: array<int, string>}>
     */
    private function saved(): array
    {
        $out = [];
        foreach ($this->settings->all(\App\Support\Company::allPage(), self::PROVIDER) as $key => $value) {
            if (!preg_match('/^table\.([a-z][a-z0-9_]{0,63})$/', $key, $m)) continue;
            $v = json_decode((string) $value, true);
            $ok = is_array($v) && is_array($v['read'] ?? null) && is_array($v['write'] ?? null);
            $out[$m[1]] = $ok ? ['read' => array_values(array_filter($v['read'], 'is_string')), 'write' => array_values(array_filter($v['write'], 'is_string'))] : null;
        }

        return $out;
    }

    // ---- the CEO's actions ----

    /**
     * Save one table's read and write columns (both lists empty = the table is off). Only the table's real columns are
     * kept; a column that can be written can be read too.
     * @return ?string the problem, or null when saved
     */
    public function saveTable(mixed $table, mixed $read, mixed $write, ?int $userId): ?string
    {
        if (!is_string($table) || !in_array($table, $this->tableListing(), true)) return 'Pick one of this site\'s tables.';
        $columns = $this->columns($table);
        if (!$this->uniqueId($table)) return 'This table\'s id is not its primary key or a unique index, so a step cannot use it.';
        $pick = fn ($list) => array_values(array_filter($columns, fn ($c) => in_array($c, is_array($list) ? array_filter($list, 'is_string') : [], true) && !self::neverColumn($c)));
        $write = array_values(array_diff($pick($write), self::NEVER_WRITE));
        $read = array_values(array_unique(array_merge($pick($read), $write)));
        $read = array_values(array_filter($columns, fn ($c) => in_array($c, $read, true)));
        $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, 'table.' . $table, json_encode(['read' => $read, 'write' => $write], JSON_UNESCAPED_UNICODE), false, $userId, true);
        self::forgetSchema($table);

        return null;
    }

    /** @return ?string the problem, or null when saved */
    public function saveHosts(mixed $text, ?int $userId): ?string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', is_string($text) ? $text : '')), fn ($l) => $l !== ''));
        $hosts = [];
        foreach ($lines as $l) {
            $h = self::host($l);
            if ($h === '' || !str_contains($h, '.')) return '"' . mb_substr($l, 0, 60) . '" is not a host name (e.g. likha.example.com).';
            $hosts[$h] = true;
        }
        if (count($hosts) > self::MAX_HOSTS) return 'At most ' . self::MAX_HOSTS . ' hosts.';
        $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, 'api_hosts', json_encode(array_keys($hosts)), false, $userId, true);

        return null;
    }

    public static function forgetSchema(string $table): void
    {
        foreach (['columns', 'types', 'indexes', 'unique-id'] as $k) Cache::forget('table-steps:' . $k . ':' . $table);
    }
}
