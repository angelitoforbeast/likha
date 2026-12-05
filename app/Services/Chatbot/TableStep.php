<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

/**
 * The flow's table steps (spec 355): Get row (found / not_found / failed), Insert row, Update row and Upsert (next /
 * failed), on a saved source (TableSources): a Google Sheet tab, one of our own tables (the CEO's allowlist, TableSettings)
 * or an API. A failing or slow source never stops the flow: the step takes failed with a short reason, within the call
 * limits, and a source that fails BREAKER_FAILURES times in a row is skipped for BREAKER_SECONDS so a burst of customers
 * does not each wait for it. Update and Upsert touch one row. A write of a run's step is done once (keyed by the run and
 * the node). The Test tab writes nothing: Get row really reads (into the test customer's fields), and the writes say what
 * they would do.
 */
class TableStep
{
    public const TYPES = ['get_row' => 'Get row', 'insert_row' => 'Insert row', 'update_row' => 'Update row', 'upsert_row' => 'Upsert'];
    public const PICKS = ['newest' => 'the newest', 'oldest' => 'the oldest', 'error' => 'none: go to failed'];
    public const MATCHES = ['exact' => 'exact', 'loose' => 'ignore case and extra spaces'];
    public const EMPTY = ['skip' => 'leave the cell as it is', 'clear' => 'clear the cell'];
    public const MISSING = 'Source missing';
    public const BREAKER_FAILURES = 5;
    public const BREAKER_WINDOW = 60;
    public const BREAKER_SECONDS = 60;
    /**
     * Amendment 355-1: the writes of the customer's runs, kept in their own run state (a hidden customer field, a database
     * row, never a cache): "<flow>:<run>:<node>" => {state: writing|done, note, at}. The newest CLAIMS are kept.
     */
    public const WRITES = '__table_writes';
    public const CLAIMS = 50;
    public const UPSERT_EXACT = 'Upsert on our tables matches exactly only ("ignore case and extra spaces" is not allowed there)';

    public function __construct(private TableSources $sources, private TableSettings $settings, private ChatbotSheet $sheet, private WebhookUrl $urls)
    {
    }

    /** "Ignore case and extra spaces": lowercase, trimmed, one space between words. */
    public static function loose(string $v): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $v)));
    }

    /** Does a cell match the lookup value? Text only; a blank cell never matches. */
    public static function same(string $cell, string $value, bool $loose): bool
    {
        if (trim($cell) === '' || trim($value) === '') return false;

        return $loose ? self::loose($cell) === self::loose($value) : $cell === $value;
    }

    /** @return array{port: string, note: string, no_order?: bool} */
    public function run(FlowRun $run, string $nodeId, string $type, array $c): array
    {
        $source = ($id = TableSources::cleanId($c['source'] ?? '')) !== '' ? $this->sources->find($id) : null;
        if ($source === null) {
            $run->event('table', $nodeId, ['step' => $type, 'result' => 'failed', 'error' => self::MISSING]);

            return ['port' => 'failed', 'note' => self::MISSING . ': pick a source in the step'];
        }
        try {
            return match ($type) {
                'get_row' => $this->get($run, $nodeId, $source, $c),
                'insert_row' => $this->insert($run, $nodeId, $source, $c),
                'update_row', 'upsert_row' => $this->change($run, $nodeId, $type, $source, $c),
                default => ['port' => 'failed', 'note' => 'Unknown step'],
            };
        } catch (TableStepFailed $e) {
            // A Test run never counts toward the pause of a source (amendment 355-1).
            if ($e->outage && !$run->test) $this->strike($source['id']);
            $run->event('table', $nodeId, ['step' => $type, 'source' => $source['name'], 'result' => 'failed', 'error' => $e->getMessage()]);

            return ['port' => 'failed', 'note' => self::TYPES[$type] . ' failed: ' . $e->getMessage()];
        }
    }

    private function get(FlowRun $run, string $nodeId, array $s, array $c): array
    {
        $value = $this->lookupValue($run, $c);
        $column = (string) ($c['column'] ?? '');
        $saves = array_values(array_filter((array) ($c['save'] ?? []), fn ($r) => is_array($r) && ($r['column'] ?? '') !== '' && ($r['field'] ?? '') !== ''));
        $this->allow($s, 'get_row', $column, array_column($saves, 'column'), []);
        if ($value === '') {
            $run->event('table', $nodeId, ['step' => 'get_row', 'source' => $s['name'], 'result' => 'not_found', 'error' => 'empty value']);

            return ['port' => 'not_found', 'note' => 'Nothing to look for (the value is empty): not_found, nothing read'];
        }
        if ($run->test && $s['kind'] === 'api' && empty($s['lookup_only'])) {
            throw new TableStepFailed('Test: the API was not called (mark the source "lookup only" to call it in Test)');
        }
        $found = $this->find($s, $column, $value, $c, array_column($saves, 'column'));
        $matches = self::matches($found['total']);
        if ($found['total'] === 0) {
            $run->event('table', $nodeId, ['step' => 'get_row', 'source' => $s['name'], 'result' => 'not_found', 'matches' => '0']);

            return ['port' => 'not_found', 'note' => 'No row has ' . $column . ' = ' . self::short($value) . ' (0 matches)'];
        }
        $row = $this->choose($found, $c);
        $saved = [];
        foreach ($saves as $r) {
            $v = (string) ($row['values'][$r['column']] ?? '');
            $v = $v === TableApi::NOT_TEXT ? '' : mb_substr($v, 0, FlowGraph::MAX_TEXT);
            $field = ChatbotVars::norm((string) $r['field']);
            if ($field === '' || str_starts_with($field, '__')) continue;
            $run->fields->set($field, $v);
            $run->event('field', $nodeId, ['op' => 'set', 'field' => $field, 'value' => $v]);
            $saved[] = mb_strtoupper($field);
        }
        $run->event('table', $nodeId, ['step' => 'get_row', 'source' => $s['name'], 'result' => 'found', 'row' => $row['ref'], 'matches' => (string) $found['total']]);

        return ['port' => 'found', 'note' => ($run->test ? 'Test: ' : '') . 'Found ' . self::rowName($s, $row['ref']) . ' (' . $matches . ')' . ($saved ? '; saved ' . implode(', ', $saved) : '')];
    }

    private function insert(FlowRun $run, string $nodeId, array $s, array $c): array
    {
        $values = $this->values($run, (array) ($c['values'] ?? []), false);
        $this->allow($s, 'insert_row', '', [], array_keys($values));
        if (!$values) throw new TableStepFailed('No column to write');
        if ($run->test) return $this->test($run, $nodeId, 'insert_row', $s, 'Test: would insert into ' . $s['name'] . ': ' . self::list($values));
        if ($off = $this->switchedOff($run, $nodeId, 'insert_row', $s)) return $off;

        return $this->once($run, $nodeId, 'insert_row', $s, function () use ($s, $values) {
            $ref = $this->driver($s)->insert($values);

            return ['inserted', $ref, 'Inserted ' . ($ref !== '' ? self::rowName($s, $ref) . ' into ' : 'a row into ') . $s['name']];
        });
    }

    /** Update row and Upsert: one row, found by the lookup (the API finds it itself). */
    private function change(FlowRun $run, string $nodeId, string $type, array $s, array $c): array
    {
        $upsert = $type === 'upsert_row';
        $value = $this->lookupValue($run, $c);
        $column = (string) ($c['column'] ?? '');
        $values = $this->values($run, (array) ($c['values'] ?? []), ($c['empty'] ?? 'skip') !== 'clear');
        $this->allow($s, $type, $column, [], array_keys($values));
        if ($upsert && $s['kind'] === 'table' && ($c['match'] ?? 'exact') === 'loose') throw new TableStepFailed(self::UPSERT_EXACT);
        if ($value === '') throw new TableStepFailed($upsert ? 'The key is empty: nothing written' : 'Nothing to look for (the value is empty): nothing written');
        // Upsert's new row has the key too (so the next run finds it).
        $insertValues = $upsert ? [$column => ['text' => $value, 'cell' => (preg_match(ChatbotVars::PATTERN, (string) ($c['value'] ?? '')) ? "'" : '') . $value]] + $values : $values;
        if (!$values && !$upsert) {
            $run->event('table', $nodeId, ['step' => $type, 'source' => $s['name'], 'result' => 'skipped', 'error' => 'every value is empty']);

            return ['port' => 'next', 'note' => 'Nothing to update: every value is empty (left as it is)'];
        }

        if ($s['kind'] === 'api') {
            if ($run->test) return $this->test($run, $nodeId, $type, $s, 'Test: would call ' . $s['name'] . ' to ' . ($upsert ? 'upsert' : 'update') . ' the row with ' . $column . ' = ' . self::short($value) . ': ' . self::list($values));
            if ($off = $this->switchedOff($run, $nodeId, $type, $s)) return $off;

            return $this->once($run, $nodeId, $type, $s, function () use ($s, $upsert, $column, $value, $values) {
                $result = (new TableApi($s, $this->urls))->write($upsert ? 'upsert' : 'update', $column, $value, $values);

                return [$result, '', ucfirst($result) . ' the row with ' . $column . ' = ' . self::short($value) . ' in ' . $s['name']];
            });
        }

        $loose = ($c['match'] ?? 'exact') === 'loose';
        $pick = (string) ($c['pick'] ?? 'newest');
        if ($run->test || $s['kind'] === 'sheet') {
            $found = $this->find($s, $column, $value, $c, []);
            if ($found['total'] === 0 && !$upsert) throw new TableStepFailed('No row found (' . $column . ' = ' . self::short($value) . ')');
            $row = $found['total'] === 0 ? null : $this->choose($found, $c);
            $matches = self::matches($found['total']);
            if ($run->test) {
                return $this->test($run, $nodeId, $type, $s, $row === null ? 'Test: no row has ' . $column . ' = ' . self::short($value) . '; would insert into ' . $s['name'] . ': ' . self::list($insertValues)
                    : 'Test: would update ' . self::rowName($s, $row['ref']) . ' (' . $matches . ') with ' . ($values ? self::list($values) : 'nothing (every value is empty)'));
            }
            if ($off = $this->switchedOff($run, $nodeId, $type, $s)) return $off;

            $headers = $found['headers'] ?? null; // a sheet's row 1 as the lookup read it (no second read)

            return $this->once($run, $nodeId, $type, $s, function () use ($s, $row, $values, $insertValues, $matches, $headers) {
                $d = $this->driver($s);
                if ($row === null) {
                    $ref = $d->insert($insertValues, $headers);

                    return ['inserted', $ref, 'Inserted ' . ($ref !== '' ? self::rowName($s, $ref) : 'a row') . ' (no row matched)'];
                }
                if ($values) $d->update($row['ref'], $values, $headers);

                return ['updated', $row['ref'], 'Updated ' . self::rowName($s, $row['ref']) . ' (' . $matches . ')'];
            });
        }

        // Our table, live: the lookup and the write in one transaction (TableInternal).
        if ($off = $this->switchedOff($run, $nodeId, $type, $s)) return $off;

        return $this->once($run, $nodeId, $type, $s, function () use ($s, $upsert, $column, $value, $loose, $pick, $values, $insertValues, $c) {
            $d = $this->driver($s);
            if ($upsert) {
                [$result, $ref] = $d->upsert($column, $value, $loose, $pick, ['update' => $values, 'insert' => $insertValues], fn ($found) => $this->choose($found, $c));

                return [$result, $ref, ucfirst($result) . ' ' . self::rowName($s, $ref)];
            }
            $found = $d->find($column, $value, $loose, [], $pick === 'oldest');
            if ($found['total'] === 0) throw new TableStepFailed('No row found (' . $column . ' = ' . self::short($value) . ')');
            $row = $this->choose($found, $c);
            $d->update($row['ref'], $values);

            return ['updated', $row['ref'], 'Updated ' . self::rowName($s, $row['ref']) . ' (' . self::matches($found['total']) . ')'];
        });
    }

    /**
     * The step's columns against the source, at the run (the editor's save checks the same, saveProblem()): our table by the
     * CEO's allowlist now (a column taken off since the save fails the step), an API by its mapped fields. A sheet's names
     * are checked against its row 1 when it is read.
     */
    private function allow(array $s, string $type, string $column, array $read, array $write): void
    {
        if ($p = $this->columnProblem($s, $type, $column, $read, $write)) throw new TableStepFailed($p);
    }

    public function columnProblem(array $s, string $type, string $column, array $read, array $write): ?string
    {
        if ($s['kind'] === 'sheet') return null;
        if ($s['kind'] === 'table') {
            $t = $this->settings->table($s['table']);
            if ($t === null) return 'Table ' . $s['table'] . ' is not allowed for flow steps (table settings)';
            $what = 'Column "%s" of ' . $s['table'];
        } else {
            $t = $this->sources->columns($s);
            $what = 'Field "%s" is not mapped in ' . $s['name'];
        }
        $no = fn (string $c, string $why) => sprintf($what, mb_substr($c, 0, 60)) . ($s['kind'] === 'table' ? ' ' . $why . ' (table settings)' : '');
        if ($type !== 'insert_row' && $column !== '' && !in_array($column, $t['lookup'], true)) {
            return $no($column, in_array($column, $t['read'], true) ? 'has no index, so it cannot be searched' : 'cannot be read');
        }
        if ($type === 'upsert_row' && $column !== '' && !in_array($column, $t['write'], true)) return $no($column, 'cannot be written, and Upsert writes the key into a new row');
        foreach ($read as $r) if (!in_array($r, $t['read'], true)) return $no($r, 'cannot be read');
        foreach ($write as $w) if (!in_array($w, $t['write'], true)) return $no($w, 'cannot be written');

        return null;
    }

    /**
     * The problem of a step's config on save (FlowGraph::clean), as an exception: a column of our table that the allowlist
     * does not allow, or a field an API source does not map. A missing source is not one here (the editor flags it and
     * Publish refuses it); a blank part is named by Publish.
     */
    public function saveProblem(array $node): void
    {
        $c = (array) ($node['config'] ?? []);
        $s = ($id = TableSources::cleanId($c['source'] ?? '')) !== '' ? $this->sources->find($id) : null;
        if ($s === null) return;
        $type = (string) $node['type'];
        $col = fn ($rows) => array_values(array_filter(array_map(fn ($r) => (string) ($r['column'] ?? ''), (array) $rows), fn ($x) => $x !== ''));
        $read = $type === 'get_row' ? $col($c['save'] ?? []) : [];
        $write = $type === 'get_row' ? [] : $col($c['values'] ?? []);
        if ($p = $this->columnProblem($s, $type, $type === 'insert_row' ? '' : (string) ($c['column'] ?? ''), $read, $write)) {
            throw new InvalidArgumentException(self::TYPES[$type] . ' step ' . $node['id'] . ': ' . $p . '.');
        }
        if ($type === 'upsert_row' && $s['kind'] === 'table' && ($c['match'] ?? 'exact') === 'loose') {
            throw new InvalidArgumentException(self::TYPES[$type] . ' step ' . $node['id'] . ': ' . self::UPSERT_EXACT . '.');
        }
    }

    /** @return array{rows: array, total: int} */
    private function find(array $s, string $column, string $value, array $c, array $want): array
    {
        $loose = ($c['match'] ?? 'exact') === 'loose';
        $d = $this->driver($s);
        $found = match ($s['kind']) {
            'table' => $d->find($column, $value, $loose, $want, ($c['pick'] ?? 'newest') === 'oldest'),
            'sheet' => $d->find($column, $value, $loose, $want, ($c['pick'] ?? 'newest') === 'oldest'),
            default => $d->find($column, $value, $loose, $want),
        };
        $this->succeeded($s['id']); // the source answered: its streak of failures is over

        return $found;
    }

    /** The one row of the matches: newest (the last), oldest (the first), or failed when "error" and more than one. */
    private function choose(array $found, array $c): array
    {
        $pick = (string) ($c['pick'] ?? 'newest');
        if ($found['total'] > 1 && $pick === 'error') throw new TableStepFailed(self::matches($found['total']) . ': the step takes only one');

        return $pick === 'oldest' ? $found['rows'][0] : $found['rows'][count($found['rows']) - 1];
    }

    private function driver(array $s): TableInternal|TableSheet|TableApi
    {
        if (Cache::has($this->pauseKey($s['id']))) throw new TableStepFailed('The source is paused for ' . self::BREAKER_SECONDS . ' s after ' . self::BREAKER_FAILURES . ' failures in a row');

        return match ($s['kind']) {
            'table' => new TableInternal($this->settings, $s['table']),
            'sheet' => new TableSheet($this->sheet, $s['sheet'], $s['tab']),
            default => !empty($s['internal']) && !in_array(strtolower((string) parse_url((string) preg_replace(ChatbotVars::PATTERN, 'x', $s['url']), PHP_URL_HOST)), $this->settings->apiHosts(), true)
                ? throw new TableStepFailed('The internal API\'s host is not trusted any more (table settings)') : new TableApi($s, $this->urls),
        };
    }

    /**
     * A write done once per run and node: a second pass (a loop back to the step, a retry, a resumed run) writes nothing and
     * says so. The claim is written to the customer's run state (WRITES, a database row) before the write, so neither a
     * cache that drops keys nor a worker that dies in the middle can let it write twice. A write that failed is let go.
     */
    private function once(FlowRun $run, string $nodeId, string $type, array $s, \Closure $write): array
    {
        $run->runId ??= bin2hex(random_bytes(4));
        $key = $run->flowId . ':' . $run->runId . ':' . $nodeId;
        $claims = json_decode((string) $run->fields->get(self::WRITES), true);
        $claims = is_array($claims) ? $claims : [];
        if (isset($claims[$key])) {
            $prev = $claims[$key];
            $run->event('table', $nodeId, ['step' => $type, 'source' => $s['name'], 'result' => 'already']);
            $why = ($prev['state'] ?? '') === 'done' ? ($prev['note'] ?? '') : 'tried before, the result is not known, so not written again';

            return ['port' => 'next', 'note' => 'Already written in this run' . ($why !== '' ? ': ' . $why : ''), 'no_order' => true];
        }
        $save = function (array $claims) use ($run) {
            uasort($claims, fn ($a, $b) => ($a['at'] ?? 0) <=> ($b['at'] ?? 0));
            $run->fields->set(self::WRITES, json_encode(array_slice($claims, -self::CLAIMS, null, true), JSON_UNESCAPED_UNICODE));
        };
        $save($claims + [$key => ['state' => 'writing', 'at' => now()->getTimestamp()]]);
        try {
            [$result, $ref, $note] = $write();
        } catch (Throwable $e) {
            $save($claims); // nothing was written: a later pass may try again
            throw $e;
        }
        $save($claims + [$key => ['state' => 'done', 'note' => mb_substr($note, 0, 120), 'at' => now()->getTimestamp()]]);
        $this->succeeded($s['id']);
        $run->event('table', $nodeId, ['step' => $type, 'source' => $s['name'], 'result' => $result] + ($ref !== '' ? ['row' => $ref] : []));

        return ['port' => 'next', 'note' => $note];
    }

    private function test(FlowRun $run, string $nodeId, string $type, array $s, string $note): array
    {
        $run->event('table', $nodeId, ['step' => $type, 'source' => $s['name'], 'result' => 'test']);

        return ['port' => 'next', 'note' => $note, 'no_order' => true];
    }

    private function switchedOff(FlowRun $run, string $nodeId, string $type, array $s): ?array
    {
        if (BotcakeOutbox::enabled()) return null;
        $run->event('table', $nodeId, ['step' => $type, 'source' => $s['name'], 'result' => 'skipped']);

        return ['port' => 'next', 'note' => BotcakeOutbox::SWITCHED_OFF, 'no_order' => true];
    }

    /**
     * One more failure of a source (amendment 355-1): a streak goes on while each failure comes within BREAKER_WINDOW of the
     * one before; the BREAKER_FAILURES-th pauses the source for BREAKER_SECONDS and ends the streak. Any answer ends it too.
     */
    private function strike(string $id): void
    {
        $now = now()->getTimestamp();
        $streak = Cache::get($this->strikeKey($id));
        $n = is_array($streak) && $now - (int) ($streak['last'] ?? 0) <= self::BREAKER_WINDOW ? (int) ($streak['n'] ?? 0) + 1 : 1;
        if ($n >= self::BREAKER_FAILURES) {
            Cache::put($this->pauseKey($id), 1, self::BREAKER_SECONDS);
            Cache::forget($this->strikeKey($id));

            return;
        }
        Cache::put($this->strikeKey($id), ['n' => $n, 'last' => $now], self::BREAKER_WINDOW + 5);
    }

    /** The source answered (a lookup or a write): its streak of failures is over. */
    private function succeeded(string $id): void
    {
        Cache::forget($this->strikeKey($id));
    }

    private function strikeKey(string $id): string
    {
        return 'table-steps:strikes:' . $id;
    }

    private function pauseKey(string $id): string
    {
        return 'table-steps:paused:' . $id;
    }

    private function lookupValue(FlowRun $run, array $c): string
    {
        return mb_substr(trim($run->text((string) ($c['value'] ?? ''))), 0, FlowGraph::MAX_TEXT);
    }

    /**
     * The values of the step's rows, each filled once: text (our table, an API) and cell (a sheet: with the apostrophe when
     * the template has a variable, so customer text is never a formula, a number or a date there). $skipEmpty leaves out
     * the blank ones. @return array<string, array{text: string, cell: string}>
     */
    private function values(FlowRun $run, array $rows, bool $skipEmpty): array
    {
        $vars = $run->vars();
        $out = [];
        foreach ($rows as $r) {
            $column = is_array($r) ? (string) ($r['column'] ?? '') : '';
            if ($column === '') continue;
            $tpl = (string) ($r['value'] ?? '');
            $text = mb_substr(ChatbotVars::interpolate($tpl, $vars), 0, FlowGraph::MAX_TEXT);
            if ($skipEmpty && trim($text) === '') continue;
            $cell = ChatbotVars::sheetCell($tpl, $vars);
            $out[$column] = ['text' => $text, 'cell' => mb_substr($cell, 0, FlowGraph::MAX_TEXT + (str_starts_with($cell, "'") && $cell !== $text ? 1 : 0))];
        }

        return $out;
    }

    private static function matches(int $n): string
    {
        return ($n > TableInternal::MAX_ROWS ? TableInternal::MAX_ROWS . '+' : $n) . ' match' . ($n === 1 ? '' : 'es');
    }

    private static function rowName(array $s, string $ref): string
    {
        return $ref === '' ? 'the row' : ($s['kind'] === 'api' ? 'item ' . $ref : 'row ' . $ref);
    }

    private static function short(string $v): string
    {
        return '"' . mb_substr($v, 0, 60) . (mb_strlen($v) > 60 ? '…' : '') . '"';
    }

    /** "STATUS = Confirmed, NAME = Ana", cut short (for the notes). */
    private static function list(array $values): string
    {
        $s = implode(', ', array_map(fn ($k, $v) => $k . ' = ' . $v['text'], array_keys($values), $values));

        return mb_substr($s, 0, 300) . (mb_strlen($s) > 300 ? '…' : '');
    }
}
