<?php

namespace App\Services\Chatbot;

use Google\Service\Exception as GoogleException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * A Google Sheet tab as a table step's source (spec 355), through ChatbotSheet (the same client and service account).
 * Row 1 holds the column names, matched exactly. A lookup reads at most MAX_ROWS rows as shown in the sheet (text, so a
 * leading 0, a date or 1,200.50 stay as written); a tab with more is refused. A write is one call: the chosen cells of one
 * row, or one new row at the end. Each Google call has the 8 s limit and one retry on a quota answer (429).
 */
class TableSheet
{
    public const MAX_ROWS = 5000;
    public const RETRY_SECONDS = 1;

    public function __construct(private ChatbotSheet $sheet, private string $id, private string $tab)
    {
    }

    /**
     * @return array{rows: array<int, array{ref: string, values: array<string, string>}>, total: int, headers: array<int, string>}
     *         headers: row 1 as read, for the Update or Upsert that follows (amendment 355-1: no second read)
     */
    public function find(string $column, string $value, bool $loose, array $want, bool $oldest): array
    {
        $all = $this->call(fn () => $this->sheet->rows($this->id, $this->tab, self::MAX_ROWS + 2));
        if (count($all) > self::MAX_ROWS + 1) throw new TableStepFailed('The tab has more than ' . number_format(self::MAX_ROWS) . ' rows, the most a step reads');
        $headers = $all[0] ?? [];
        $at = $this->index($headers, array_values(array_unique(array_merge([$column], $want))));

        $out = [];
        foreach (array_slice($all, 1, null, true) as $i => $r) {
            if (!TableStep::same((string) ($r[$at[$column]] ?? ''), $value, $loose)) continue;
            $values = [];
            foreach ($at as $name => $k) $values[$name] = (string) ($r[$k] ?? '');
            $out[] = ['ref' => (string) ($i + 1), 'values' => $values]; // the sheet's row number (row 1 = the names)
        }

        return ['rows' => $out, 'total' => count($out), 'headers' => $headers];
    }

    /**
     * @param array<string, array{cell: string}> $values
     * @param ?array<int, string> $headers row 1 from the lookup just before (Upsert), or null to read it now
     * @return string the new row's number
     */
    public function insert(array $values, ?array $headers = null): string
    {
        $headers ??= $this->call(fn () => $this->sheet->freshHeaders($this->id, $this->tab));
        $at = $this->index($headers, array_keys($values));
        $row = array_fill(0, max($at) + 1, '');
        foreach ($at as $name => $k) $row[$k] = (string) $values[$name]['cell'];
        $range = $this->call(fn () => $this->sheet->appendRow($this->id, $this->tab, $row));

        return is_string($range) && preg_match('/![A-Z]+(\d+)/', $range, $m) ? $m[1] : '';
    }

    /**
     * @param array<string, array{cell: string}> $values
     * @param ?array<int, string> $headers row 1 from the lookup that found the row, or null to read it now
     */
    public function update(string $ref, array $values, ?array $headers = null): void
    {
        $headers ??= $this->call(fn () => $this->sheet->freshHeaders($this->id, $this->tab));
        $at = $this->index($headers, array_keys($values));
        $cells = [];
        foreach ($at as $name => $k) $cells[self::letter($k) . (int) $ref] = (string) $values[$name]['cell'];
        $this->call(fn () => $this->sheet->setCells($this->id, $this->tab, $cells));
    }

    /** The place of each named column in row 1 (exact names); a missing one fails the step. @return array<string, int> */
    private function index(array $headers, array $names): array
    {
        $at = [];
        foreach ($names as $n) {
            $k = array_search($n, $headers, true);
            if ($k === false) throw new TableStepFailed('Column "' . mb_substr($n, 0, 60) . '" is not in row 1 of the tab (renamed or removed?)');
            $at[$n] = (int) $k;
        }

        return $at;
    }

    /** A, B, … Z, AA, AB … for a column place from 0. */
    public static function letter(int $k): string
    {
        $s = '';
        for ($k++; $k > 0; $k = intdiv($k - 1, 26)) $s = chr(65 + ($k - 1) % 26) . $s;

        return $s;
    }

    /** One Google call, once more after a quota answer; every refusal as a short reason (never Google's own message). */
    private function call(\Closure $work): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $work();
            } catch (TableStepFailed $e) {
                throw $e;
            } catch (GoogleException $e) {
                $quota = $e->getCode() === 429 || preg_match('/rateLimitExceeded|RESOURCE_EXHAUSTED|quota/i', $e->getMessage());
                if ($quota && $try === 1) {
                    Sleep::for(self::RETRY_SECONDS)->seconds();
                    continue;
                }
                throw $this->plain($e, (bool) $quota);
            } catch (Throwable $e) {
                Log::warning('table step: sheet call failed', ['error' => class_basename($e)]);
                throw new TableStepFailed('Google did not answer in time', true);
            }
        }
    }

    private function plain(GoogleException $e, bool $quota): TableStepFailed
    {
        $code = (int) $e->getCode();
        $text = mb_strtolower($e->getMessage());
        if ($quota) return new TableStepFailed('Google\'s limit was reached (quota): try again in a minute', true);
        if ($code === 403 || $code === 404 || str_contains($text, 'permission') || str_contains($text, 'not found')) {
            return new TableStepFailed('The service account can\'t open this sheet: share it with ' . ChatbotSheet::SHARE_EMAIL . ' as Editor');
        }
        if (str_contains($text, 'unable to parse range')) return new TableStepFailed('The tab "' . mb_substr($this->tab, 0, 60) . '" was not found (renamed?)');
        Log::warning('table step: Google refused', ['code' => $code]);

        return new TableStepFailed('Google refused the call (HTTP ' . $code . ')', $code >= 500);
    }
}
