<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An API as a table step's source (spec 355): one call per step (Get row: action get; Insert, Update, Upsert: that action),
 * https to a public address only (checked again at the call, and the connection pinned to the checked address), no
 * redirect, 8 s (5 s to connect), and an answer of at most 1 MB that must be UTF-8 JSON. The link and body are the CEO's
 * templates; the step's values go in once (never expanded again): URL-encoded in the link, as JSON strings in the body.
 * The answer is untrusted data: only the mapped fields are read, and only text, numbers and true/false become values.
 */
class TableApi
{
    public const TIMEOUT = 8;
    public const CONNECT_TIMEOUT = 5;
    public const MAX_BYTES = 1048576;
    /** Marks a mapped value that is a list or an object, not text: saved as blank. */
    public const NOT_TEXT = "\0not-text";

    public function __construct(private array $source, private WebhookUrl $urls)
    {
    }

    /** @return array{rows: array<int, array{ref: string, values: array<string, string>}>, total: int} */
    public function find(string $column, string $value, bool $loose, array $want): array
    {
        $paths = array_column($this->source['fields'], 'path', 'column');
        foreach (array_merge([$column], $want) as $c) if (!isset($paths[$c])) throw new TableStepFailed('Field "' . mb_substr($c, 0, 60) . '" is not mapped in the source');
        $res = $this->call('get', $column, $value, []);
        if ($res === null) return ['rows' => [], 'total' => 0]; // 404: no such row
        $out = [];
        foreach ($this->items($res) as $i => $item) {
            $values = [];
            foreach (array_unique(array_merge([$column], $want)) as $c) $values[$c] = self::text(self::at($item, $paths[$c]));
            if ($values[$column] === self::NOT_TEXT || !TableStep::same($values[$column], $value, $loose)) continue;
            $out[] = ['ref' => (string) ($i + 1), 'values' => $values];
        }

        return ['rows' => $out, 'total' => count($out)];
    }

    /** @param array<string, array{text: string}> $values */
    public function insert(array $values): string
    {
        $this->call('insert', '', '', $values);

        return '';
    }

    /**
     * Update or upsert: one call, and the API finds the row. A 404 answer on an update is "no row found". The upsert's
     * result is the answer's "result" when it says updated or inserted.
     * @return string updated | inserted | upserted
     */
    public function write(string $action, string $column, string $value, array $values): string
    {
        $res = $this->call($action, $column, $value, $values);
        if ($res === null) throw new TableStepFailed($action === 'update' ? 'No row found' : 'The API answered 404');
        $said = is_array($res) && is_string($res['result'] ?? null) ? strtolower(trim($res['result'])) : '';

        return $action === 'update' ? 'updated' : (in_array($said, ['updated', 'inserted'], true) ? $said : 'upserted');
    }

    /**
     * The call. null = the API answered 404 (for get: no row). Every other problem fails the step with a short reason.
     * @param array<string, array{text: string}> $values
     */
    private function call(string $action, string $column, string $value, array $values): ?array
    {
        $holes = ['action' => $action, 'column' => $column, 'value' => $value];
        $fields = (object) array_map(fn ($v) => (string) $v['text'], $values);
        $url = (string) preg_replace_callback(ChatbotVars::PATTERN, fn ($m) => rawurlencode((string) ($holes[ChatbotVars::norm($m[1])] ?? '')), $this->source['url']);
        $saved = strtolower((string) parse_url((string) preg_replace(ChatbotVars::PATTERN, 'x', $this->source['url']), PHP_URL_HOST));
        $check = $this->urls->check($url);
        if ($check['problem'] !== null || $check['host'] !== $saved) throw new TableStepFailed('The source\'s link is not allowed now: ' . ($check['problem'] ?? 'its host changed'));

        $method = $this->source['method'];
        $body = $method === 'GET' ? null : $this->body($holes, $fields);
        $pin = filter_var(trim($check['host'], '[]'), FILTER_VALIDATE_IP) || $check['ip'] === null ? []
            : [CURLOPT_RESOLVE => [$check['host'] . ':' . $check['port'] . ':' . (str_contains($check['ip'], ':') ? '[' . $check['ip'] . ']' : $check['ip'])]];
        $secret = (string) ($this->source['secret'] ?? '');
        $headers = $secret !== '' ? [($this->source['auth_header'] ?: 'Authorization') => ($this->source['auth_bearer'] ? 'Bearer ' : '') . $secret] : [];
        $res = self::transfer($method, $url, $headers, $body, $pin, (string) ($this->source['id'] ?? ''));

        $status = $res['status'];
        $raw = $res['body'];
        // A 404 is "no such row" only when the API says so in JSON or with nothing (amendment 355-1): a 404 page of a
        // proxy or a moved link is a failure, never "not found".
        if ($status === 404) {
            if (trim($raw) === '' || (mb_check_encoding($raw, 'UTF-8') && json_decode($raw) !== null) || trim($raw) === 'null') return null;
            throw new TableStepFailed('The API answered 404 with something that is not JSON (a wrong link?)');
        }
        if ($status >= 300 && $status < 400) throw new TableStepFailed('The API answered with a redirect (HTTP ' . $status . '), which is not followed');
        if ($status === 429) throw new TableStepFailed('The API\'s limit was reached (HTTP 429)', true);
        if ($status < 200 || $status >= 300) throw new TableStepFailed('The API answered HTTP ' . $status . self::reason($status, $raw), $status >= 500);
        if ($action !== 'get' && trim($raw) === '') return [];
        if (!mb_check_encoding($raw, 'UTF-8')) throw new TableStepFailed('The answer is not UTF-8 text');
        $json = json_decode($raw, true, 64, JSON_BIGINT_AS_STRING);
        if (!is_array($json)) throw new TableStepFailed(preg_match('/^\s*</', $raw) ? 'The answer is HTML, not JSON' : 'The answer is not JSON');

        return $json;
    }

    /**
     * One HTTP call with the limits (amendment 355-1): 8 s (5 s to connect), no redirect, the connection pinned ($pin, curl
     * options), and never more than MAX_BYTES of answer in memory. The answer is taken as sent (decode_content off, and
     * "Accept-Encoding: identity"): a compressed answer (Content-Encoding) is refused before its body, so 1 MB on the wire
     * can never become 200 MB here. A Content-Length over the cap is refused at the headers; a longer body without one is
     * cut off by curl as it comes (the transfer stops at MAX_BYTES + 1).
     * @return array{status: int, body: string}
     */
    public static function transfer(string $method, string $url, array $headers, mixed $json, array $pin = [], string $source = ''): array
    {
        $cut = '';
        $options = [
            'allow_redirects' => false, 'decode_content' => false, 'http_errors' => false,
            'on_headers' => function ($r) use (&$cut) {
                $enc = strtolower(trim($r->getHeaderLine('Content-Encoding')));
                if ($enc !== '' && $enc !== 'identity') throw new \RuntimeException($cut = 'encoded');
                if ((int) $r->getHeaderLine('Content-Length') > self::MAX_BYTES) throw new \RuntimeException($cut = 'large');
            },
            'curl' => $pin + [
                CURLOPT_NOPROGRESS => false,
                CURLOPT_XFERINFOFUNCTION => function ($ch, $total, $done) use (&$cut) {
                    if ($done <= self::MAX_BYTES) return 0;
                    $cut = 'large';

                    return 1; // stops the transfer
                },
            ],
        ];
        $req = Http::acceptJson()->withHeaders($headers + ['Accept-Encoding' => 'identity'])->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)->withOptions($options);
        try {
            $res = $json === null ? $req->send($method, $url) : $req->send($method, $url, ['json' => $json]);
        } catch (Throwable $e) {
            // The message of a transport error can hold the link (and a key in it): the class name only.
            Log::warning('table step: API call failed', ['source' => $source, 'error' => class_basename($e)]);
            if ($cut === 'encoded') throw new TableStepFailed('The answer is compressed (Content-Encoding), which a step does not take');
            throw new TableStepFailed($cut === 'large' ? 'The answer is over 1 MB' : 'The API did not answer (timeout or refused)', $cut === '');
        }
        $enc = strtolower(trim($res->header('Content-Encoding')));
        if ($enc !== '' && $enc !== 'identity') throw new TableStepFailed('The answer is compressed (Content-Encoding), which a step does not take');
        $raw = $res->body();
        if (strlen($raw) > self::MAX_BYTES) throw new TableStepFailed('The answer is over 1 MB');

        return ['status' => $res->status(), 'body' => $raw];
    }

    /**
     * The body: the CEO's JSON template with each placeholder string filled once ("{{fields}}" alone is the values as an
     * object), or the default {action, column, value, fields}. The template is parsed first, so no value can change the JSON.
     */
    private function body(array $holes, object $fields): array|object
    {
        $tpl = trim((string) $this->source['body']);
        if ($tpl === '') return ['action' => $holes['action'], 'column' => $holes['column'], 'value' => $holes['value'], 'fields' => $fields];
        $fill = function ($v) use (&$fill, $holes, $fields) {
            if (is_array($v)) return array_map($fill, $v);
            if (!is_string($v)) return $v;
            if (preg_match('/^\{\{\s*fields\s*\}\}$/i', $v)) return $fields;

            return (string) preg_replace_callback(ChatbotVars::PATTERN, fn ($m) => ChatbotVars::norm($m[1]) === 'fields'
                ? (string) json_encode($fields, JSON_UNESCAPED_UNICODE) : (string) ($holes[ChatbotVars::norm($m[1])] ?? ''), $v);
        };

        return $fill(json_decode($tpl, true));
    }

    /**
     * Spec 412: the short reason of a refusal (4xx) whose JSON answer has a string "reason" (the booking API's "That time
     * was just taken"), as ": <reason>", one line of at most 120 characters, so the step's failed port can tell why; ''
     * for anything else.
     */
    public static function reason(int $status, string $raw): string
    {
        if ($status < 400 || $status >= 500 || strlen($raw) > 10000 || !mb_check_encoding($raw, 'UTF-8')) return '';
        $json = json_decode($raw, true);
        $r = is_array($json) && is_string($json['reason'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $json['reason'])) : '';

        return $r === '' ? '' : ': ' . mb_substr($r, 0, 120);
    }

    /** The rows of an answer: the list (or the one object) at the source's rows path. @return array<int, array> */
    private function items(array $res): array
    {
        $path = (string) $this->source['rows_path'];
        $at = $path === '' ? $res : self::at($res, $path, $missing);
        if ($missing ?? false) throw new TableStepFailed('The answer has no "' . mb_substr($path, 0, 60) . '"');
        if ($at === null) return [];
        if (!is_array($at)) throw new TableStepFailed('"' . mb_substr($path ?: 'the answer', 0, 60) . '" is not a list or an object');
        if (!array_is_list($at)) return [$at];

        return array_values(array_filter($at, 'is_array'));
    }

    /** The value at a dot path (list places are numbers), or null; $missing is true when a step of the path is not there. */
    public static function at(mixed $data, string $path, ?bool &$missing = null): mixed
    {
        $missing = false;
        foreach (explode('.', $path) as $k) {
            if (!is_array($data) || !array_key_exists($k, $data)) {
                $missing = true;

                return null;
            }
            $data = $data[$k];
        }

        return $data;
    }

    /** An answer's value as text: text as it is, numbers and true/false written out, null blank, a list or object NOT_TEXT. */
    public static function text(mixed $v): string
    {
        return match (true) {
            $v === null => '',
            is_bool($v) => $v ? 'true' : 'false',
            is_string($v) => mb_check_encoding($v, 'UTF-8') ? $v : (string) mb_scrub($v, 'UTF-8'),
            is_int($v), is_float($v) => (string) $v,
            default => self::NOT_TEXT,
        };
    }
}
