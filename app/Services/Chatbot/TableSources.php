<?php

namespace App\Services\Chatbot;

use App\Services\ChatblastSetupCheck;
use App\Services\PageSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The saved sources of the flow's table steps (spec 355): set up once by the CEO, picked by a step by id. Rows in
 * page_settings of the reserved page "_all", provider table_steps (with TableSettings), the shape of the webhook
 * destinations (spec 321), so each change keeps a history row:
 * - s<id>.info: JSON {name, kind, ..., added_at, deleted}. kind sheet: {sheet, tab}; kind table: {table}; kind api: {url,
 *   method, internal, auth_header, auth_bearer, body, rows_path, fields: [{column, path}], lookup_only, last4};
 * - s<id>.secret: the API key, encrypted (is_secret). On delete every secret row of it gets a null value (gone, not hidden).
 * No method here hands a key, a URL or a sheet id to the editor: forEditor() is the id, name, kind and column names only.
 */
class TableSources
{
    public const PAGE = ChatblastSetupCheck::ALL_PAGE;
    public const PROVIDER = TableSettings::PROVIDER;
    public const ID = '/^s[a-f0-9]{8}$/D';
    public const KINDS = ['sheet' => 'Google Sheet', 'table' => 'Our table', 'api' => 'API'];
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH'];
    /** The placeholders an API source's link and body may use (the body may also use {{fields}}). */
    public const URL_HOLES = ['action', 'column', 'value'];
    public const BODY_HOLES = ['action', 'column', 'value', 'fields'];
    public const MAX_NAME = 80;
    public const MAX_BODY = 5000;
    public const MAX_FIELDS = 30;
    public const MAX = 50;
    public const PATH = '/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/D';

    public function __construct(private PageSettings $settings, private TableSettings $tables, private WebhookUrl $urls)
    {
    }

    /** A source id the step may name, or '' for anything else. */
    public static function cleanId(mixed $id): string
    {
        return is_string($id) && preg_match(self::ID, $id) ? $id : '';
    }

    /**
     * The sources that are not deleted, in the order they were added. secret is '' when there is none or it cannot be read.
     * @return array<string, array>
     */
    public function all(): array
    {
        if (!Schema::hasTable('page_settings')) return [];
        $raw = $this->settings->all(\App\Support\Company::allPage(), self::PROVIDER);
        $out = [];
        foreach ($raw as $k => $v) {
            if (!preg_match('/^(s[a-f0-9]{8})\.info$/', $k, $m)) continue;
            $info = json_decode((string) $v, true);
            if (!is_array($info) || !empty($info['deleted']) || !isset(self::KINDS[$info['kind'] ?? ''])) continue;
            $out[$m[1]] = ['id' => $m[1], 'name' => (string) ($info['name'] ?? ''), 'kind' => $info['kind'], 'added_at' => $info['added_at'] ?? null]
                + self::shape($info) + ['secret' => (string) ($raw[$m[1] . '.secret'] ?? '')];
        }
        uasort($out, fn ($a, $b) => strcmp((string) $a['added_at'], (string) $b['added_at']));

        return $out;
    }

    public function find(string $id): ?array
    {
        return preg_match(self::ID, $id) ? ($this->all()[$id] ?? null) : null;
    }

    /** The kind's own settings of an info row, with defaults. */
    private static function shape(array $i): array
    {
        return match ($i['kind'] ?? '') {
            'sheet' => ['sheet' => (string) ($i['sheet'] ?? ''), 'tab' => (string) ($i['tab'] ?? '')],
            'table' => ['table' => (string) ($i['table'] ?? '')],
            'api' => ['url' => (string) ($i['url'] ?? ''), 'method' => in_array($i['method'] ?? '', self::METHODS, true) ? $i['method'] : 'GET',
                'internal' => !empty($i['internal']), 'auth_header' => (string) ($i['auth_header'] ?? ''), 'auth_bearer' => !empty($i['auth_bearer']),
                'body' => (string) ($i['body'] ?? ''), 'rows_path' => (string) ($i['rows_path'] ?? ''), 'lookup_only' => !empty($i['lookup_only']),
                'fields' => array_values(array_filter((array) ($i['fields'] ?? []), fn ($f) => is_array($f) && is_string($f['column'] ?? null) && is_string($f['path'] ?? null))),
                'last4' => (string) ($i['last4'] ?? '')],
            default => [],
        };
    }

    /**
     * The columns of a source a step may use, without a Google call: a table's allowed columns, an API's mapped fields.
     * A sheet's are its row 1 (ChatbotSheet::headers, by the editor's columns call), so null here.
     * @return ?array{read: array<int, string>, write: array<int, string>, lookup: array<int, string>}
     */
    public function columns(array $s): ?array
    {
        if ($s['kind'] === 'table') {
            $t = $this->tables->table($s['table']);

            return $t ? ['read' => $t['read'], 'write' => $t['write'], 'lookup' => $t['lookup']] : ['read' => [], 'write' => [], 'lookup' => []];
        }
        if ($s['kind'] === 'api') {
            $names = array_values(array_unique(array_column($s['fields'], 'column')));

            return ['read' => $names, 'write' => $names, 'lookup' => $names];
        }

        return null;
    }

    /** For the flow editor: id, name, kind and the column names only (no link, key or sheet id). */
    public function forEditor(): array
    {
        return array_values(array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['name'], 'kind' => $s['kind'], 'kind_label' => self::KINDS[$s['kind']],
            'lookup_only' => !empty($s['lookup_only'])] + (($cols = $this->columns($s)) !== null ? ['columns' => $cols] : []), $this->all()));
    }

    // ---- The CEO's actions (the settings screen) ----

    /** @return array{error: ?string, field: ?string, id: ?string} */
    public function add(array $in, #[\SensitiveParameter] mixed $key, ?int $userId): array
    {
        $kind = is_string($in['kind'] ?? null) && isset(self::KINDS[$in['kind']]) ? $in['kind'] : null;
        if ($kind === null) return ['error' => 'Pick a kind: Google Sheet, our table or API.', 'field' => 'kind', 'id' => null];
        if (count($this->all()) >= self::MAX) return ['error' => 'There are ' . self::MAX . ' sources already. Delete one first.', 'field' => 'name', 'id' => null];
        [$info, $e] = $this->clean($kind, $in);
        if ($e) return $e + ['id' => null];
        $newKey = $kind === 'api' && is_string($key) && trim($key) !== '';
        if ($newKey && ($ke = WebhookDestinations::keyError($key))) return ['error' => $ke, 'field' => 'key', 'id' => null];
        $id = 's' . bin2hex(random_bytes(4));
        DB::transaction(function () use ($id, $info, $key, $newKey, $userId) {
            if ($newKey) $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, $id . '.secret', trim($key), true, $userId, true);
            $this->write($id, $info + ($info['kind'] === 'api' ? ['last4' => $newKey ? substr(trim($key), -4) : ''] : []) + ['added_at' => now()->toIso8601String()], $userId);
        });

        return ['error' => null, 'field' => null, 'id' => $id];
    }

    /**
     * A blank $key keeps the key; $clearKey removes it. A new host removes it too (amendment 355-1: a key is never sent to
     * a host it was not given for), unless a new key comes with it. The kind never changes.
     * @return array{error: ?string, field: ?string, note?: string}
     */
    public function update(string $id, array $in, #[\SensitiveParameter] mixed $key, bool $clearKey, ?int $userId): array
    {
        $s = $this->find($id);
        if ($s === null) return ['error' => 'This source is not in the list.', 'field' => 'name'];
        [$info, $e] = $this->clean($s['kind'], $in);
        if ($e) return $e;
        $newKey = $s['kind'] === 'api' && is_string($key) && trim($key) !== '';
        if ($newKey && ($ke = WebhookDestinations::keyError($key))) return ['error' => $ke, 'field' => 'key'];
        $old = $this->info($id);
        $moved = $s['kind'] === 'api' && !$newKey && ($s['last4'] ?? '') !== '' && self::host($info['url']) !== self::host($s['url']);
        $clearKey = $clearKey || $moved;
        DB::transaction(function () use ($id, $s, $info, $key, $newKey, $clearKey, $old, $userId) {
            if ($newKey) $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, $id . '.secret', trim($key), true, $userId, true);
            elseif ($clearKey && $s['kind'] === 'api') $this->wipeSecret($id, $userId);
            $last4 = $newKey ? substr(trim($key), -4) : ($clearKey ? '' : $s['last4'] ?? '');
            $this->write($id, $info + ($s['kind'] === 'api' ? ['last4' => $last4] : []) + ['added_at' => $old['added_at'] ?? now()->toIso8601String()], $userId);
        });

        return ['error' => null, 'field' => null] + ($moved ? ['note' => 'The link has a new host, so the key was removed: paste the key again.'] : []);
    }

    /** Delete: the info says deleted (history), and the value of every secret row of it (history too) is null. */
    public function delete(string $id, ?int $userId): ?string
    {
        if ($this->find($id) === null) return 'This source is not in the list.';
        DB::transaction(function () use ($id, $userId) {
            $this->write($id, array_replace($this->info($id), ['deleted' => true, 'deleted_at' => now()->toIso8601String()]), $userId);
            $this->wipeSecret($id, $userId);
        });
        PageSettings::forget(\App\Support\Company::allPage());

        return null;
    }

    private function wipeSecret(string $id, ?int $userId): void
    {
        $secret = fn () => $this->settings->pageQuery(\App\Support\Company::allPage())->where('provider', self::PROVIDER)->where('key', $id . '.secret');
        $secret()->where('active', true)->update(['active' => false, 'replaced_at' => now()]
            + ($userId && Schema::hasColumn('page_settings', 'replaced_by') ? ['replaced_by' => $userId] : []));
        $secret()->update(['value' => null, 'updated_at' => now()]);
        PageSettings::forget(\App\Support\Company::allPage());
    }

    /**
     * The info row of a kind from the form, or the problem.
     * @return array{0: array, 1: ?array{error: string, field: string}}
     */
    private function clean(string $kind, array $in): array
    {
        $name = $in['name'] ?? null;
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8') || trim($name) === '' || mb_strlen(trim($name)) > self::MAX_NAME || preg_match('/[\x00-\x1F\x7F]/u', $name)) {
            return [[], ['error' => 'Name: one line, 1 to ' . self::MAX_NAME . ' characters.', 'field' => 'name']];
        }
        $info = ['name' => trim($name), 'kind' => $kind];
        $fail = fn (string $error, string $field) => [[], ['error' => $error, 'field' => $field]];

        if ($kind === 'sheet') {
            $sheet = self::spreadsheetId($in['sheet'] ?? null);
            if ($sheet === null) return $fail('Paste the link of a Google Sheet (docs.google.com/spreadsheets/…) or its ID.', 'sheet');
            $tab = is_string($in['tab'] ?? null) ? trim($in['tab']) : '';
            if ($tab === '' || mb_strlen($tab) > 100 || preg_match('/[\x00-\x1F\x7F]/u', $tab)) return $fail('Tab: the name of the tab, 1 to 100 characters.', 'tab');

            return [$info + ['sheet' => $sheet, 'tab' => $tab], null];
        }
        if ($kind === 'table') {
            $table = is_string($in['table'] ?? null) ? $in['table'] : '';
            if ($this->tables->table($table) === null) return $fail('Pick a table that is turned on in "Our tables" above.', 'table');

            return [$info + ['table' => $table], null];
        }

        // api
        $url = is_string($in['url'] ?? null) ? trim($in['url']) : '';
        if ($e = $this->urlProblem($url, !empty($in['internal']))) return $fail($e, 'url');
        $method = is_string($in['method'] ?? null) ? strtoupper($in['method']) : '';
        if (!in_array($method, self::METHODS, true)) return $fail('Method: GET, POST, PUT or PATCH.', 'method');
        $header = is_string($in['auth_header'] ?? null) ? trim($in['auth_header']) : '';
        if ($header !== '' && !preg_match('/^[A-Za-z0-9\-]{1,60}$/D', $header)) return $fail('Key header: letters, digits and - only (e.g. Authorization or X-Api-Key).', 'auth_header');
        if (in_array(strtolower($header), ['host', 'content-length', 'content-type', 'cookie', 'transfer-encoding', 'connection'], true)) return $fail('That header cannot carry the key.', 'auth_header');
        $body = is_string($in['body'] ?? null) ? trim($in['body']) : '';
        if ($e = self::bodyProblem($body, $method)) return $fail($e, 'body');
        $rows = is_string($in['rows_path'] ?? null) ? trim($in['rows_path']) : '';
        if ($rows !== '' && (strlen($rows) > 200 || !preg_match(self::PATH, $rows))) return $fail('Rows at: a dot path like data.orders, or blank for the whole answer.', 'rows_path');
        $fields = [];
        foreach (self::fieldLines($in['fields'] ?? '') as $n => [$column, $path]) {
            if ($column === '' || mb_strlen($column) > 60 || preg_match('/[\x00-\x1F\x7F{}]/u', $column)) return $fail('Fields, line ' . ($n + 1) . ': a column name of 1 to 60 characters.', 'fields');
            if (strlen($path) > 200 || !preg_match(self::PATH, $path)) return $fail('Fields, line ' . ($n + 1) . ': the path in the answer, like status or data.status.', 'fields');
            if (in_array($column, array_column($fields, 'column'), true)) return $fail('Fields, line ' . ($n + 1) . ': "' . $column . '" is there twice.', 'fields');
            $fields[] = ['column' => $column, 'path' => $path];
        }
        if (!$fields) return $fail('Fields: at least one line "column = path in the answer".', 'fields');
        if (count($fields) > self::MAX_FIELDS) return $fail('Fields: at most ' . self::MAX_FIELDS . ' lines.', 'fields');

        return [$info + ['url' => $url, 'method' => $method, 'internal' => !empty($in['internal']), 'auth_header' => $header !== '' ? $header : 'Authorization',
            'auth_bearer' => !empty($in['auth_bearer']),
            'body' => $body, 'rows_path' => $rows, 'fields' => $fields, 'lookup_only' => !empty($in['lookup_only'])], null];
    }

    /**
     * The link of an API source with its placeholders filled by a dummy: https, a public address (WebhookUrl), placeholders
     * only after the host, and for an internal API a host on the CEO's trusted list.
     */
    public function urlProblem(string $url, bool $internal): ?string
    {
        if ($url === '' || mb_strlen($url) > WebhookUrl::MAX) return 'Link: an https:// link of at most ' . WebhookUrl::MAX . ' characters.';
        if (preg_match_all(ChatbotVars::PATTERN, $url, $m) && array_diff(array_map(fn ($n) => ChatbotVars::norm($n), $m[1]), self::URL_HOLES)) {
            return 'The link can use only {{value}}, {{column}} and {{action}}.';
        }
        $plain = (string) preg_replace(ChatbotVars::PATTERN, 'x', $url);
        $host = strtolower((string) parse_url($plain, PHP_URL_HOST));
        if ($host === '' || $host !== strtolower((string) parse_url((string) preg_replace(ChatbotVars::PATTERN, 'y.z', $url), PHP_URL_HOST))) {
            return 'Put {{value}} in the path or the query of the link, not in its host.';
        }
        if ($e = $this->urls->problem($plain)) return $e;
        if ($internal && !in_array($host, $this->tables->apiHosts(), true)) return 'An internal API must use a trusted host (add ' . $host . ' to "Trusted internal API hosts" first).';

        return null;
    }

    /** The body template: blank, or JSON whose placeholders are only the allowed ones. GET sends no body. */
    public static function bodyProblem(string $body, string $method): ?string
    {
        if ($body === '') return null;
        if ($method === 'GET') return 'A GET call sends no body: leave the body blank, or use POST.';
        if (strlen($body) > self::MAX_BODY) return 'Body: at most ' . self::MAX_BODY . ' characters.';
        if (!is_array(json_decode($body, true))) return 'Body: write JSON, with placeholders inside strings, e.g. {"waybill": "{{value}}", "set": "{{fields}}"}.';
        if (preg_match_all(ChatbotVars::PATTERN, $body, $m) && array_diff(array_map(fn ($n) => ChatbotVars::norm($n), $m[1]), self::BODY_HOLES)) {
            return 'The body can use only {{value}}, {{column}}, {{action}} and {{fields}}.';
        }

        return null;
    }

    /** @return array<int, array{0: string, 1: string}> "column = path" lines (a blank path is the column's own name) */
    public static function fieldLines(mixed $text): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', is_string($text) ? $text : '') as $line) {
            if (trim($line) === '') continue;
            [$column, $path] = array_pad(explode('=', $line, 2), 2, '');
            $out[] = [trim($column), trim($path) !== '' ? trim($path) : trim($column)];
        }

        return $out;
    }

    /** The host of an API link (its placeholders filled by a dummy), lowercase. */
    public static function host(string $url): string
    {
        return strtolower((string) parse_url((string) preg_replace(ChatbotVars::PATTERN, 'x', $url), PHP_URL_HOST));
    }

    /** The spreadsheet id from a docs.google.com link or the id itself; a link to any other host is refused. */
    public static function spreadsheetId(mixed $v): ?string
    {
        $v = is_string($v) ? trim($v) : '';
        if ($v === '' || mb_strlen($v) > 300) return null;
        if (str_contains($v, '/')) {
            $url = preg_match('#^[a-z][a-z0-9+.-]*://#i', $v) ? $v : 'https://' . $v;
            if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== 'docs.google.com') return null;
        }

        return FlowGraph::spreadsheetId($v);
    }

    private function info(string $id): array
    {
        return (array) json_decode((string) $this->settings->get(\App\Support\Company::allPage(), self::PROVIDER, $id . '.info'), true);
    }

    private function write(string $id, array $value, ?int $userId): void
    {
        $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, $id . '.info', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), false, $userId, true);
    }
}
