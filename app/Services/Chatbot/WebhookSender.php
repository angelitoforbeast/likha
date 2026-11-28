<?php

namespace App\Services\Chatbot;

use App\Models\MacroOutput;
use App\Services\OrderEncode\TelesmsOrders;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The post of an order to a saved webhook destination (spec 321): one try, 10 s, the key as a Bearer token, JSON, no
 * redirect, and the connection pinned to the address the safety check passed (so a DNS change in between cannot reach an
 * inside address). The order is posted at most once on success per destination (WebhookSends). The answer is untrusted:
 * only its status code is read, plus at most a short cleaned reason.
 */
class WebhookSender
{
    public const TIMEOUT = 10;
    public const CONNECT_TIMEOUT = 5;
    /** The Order JSON fields, every one always there (null when blank), in this order. */
    public const ORDER_JSON_FIELDS = ['external_id', 'source', 'shop_name', 'customer_name', 'customer_phone', 'item', 'cod_amount', 'province', 'city',
        'barangay', 'address', 'details', 'ordered_at'];
    private const REASON_LENGTH = 80;

    public function __construct(private WebhookUrl $urls, private TelesmsOrders $telesms)
    {
    }

    /** The Order JSON body: the TeleSMS fields (the same cleaning and details), each key always there. */
    public static function orderJson(array $payload): array
    {
        $out = [];
        foreach (self::ORDER_JSON_FIELDS as $f) $out[$f] = $payload[$f] ?? null;
        $out['details'] = $out['details'] ? $out['details'] : (object) [];

        return $out;
    }

    /** The body of $format for the row. */
    public function body(string $format, MacroOutput $row): array
    {
        $payload = $this->telesms->payload($row);

        return $format === 'order_json' ? self::orderJson($payload) : $payload;
    }

    /**
     * @param array{id: string, name: string, url: string, format: string, secret: string} $dest
     * @return array{result: string, code?: ?int, reason?: string} result: refused | no_key | skipped | sent | already | busy | failed
     */
    public function send(array $dest, MacroOutput $row, ?int $flowId, string $nodeId): array
    {
        $check = $this->urls->check($dest['url']);
        if ($check['problem'] !== null) return ['result' => 'refused', 'reason' => $check['problem']];
        if ($dest['secret'] === '') return ['result' => 'no_key'];
        if (!WebhookSends::ready()) return ['result' => 'failed', 'code' => null, 'reason' => 'not set up'];

        $body = $this->body($dest['format'], $row);
        if ($dest['format'] === 'telesms') {
            // The TeleSMS contract needs a phone and a name: an order without them is not posted.
            if ($body['customer_phone'] === '') return ['result' => 'skipped', 'reason' => 'no valid phone'];
            if ($body['customer_name'] === '') return ['result' => 'skipped', 'reason' => 'no name'];
        }

        $id = (int) $row->id;
        $claim = WebhookSends::claim($id, $dest['id'], $flowId, $nodeId);
        if ($claim === 'sent') return ['result' => 'already'];
        if ($claim === 'busy') return ['result' => 'busy'];

        $pin = filter_var(trim($check['host'], '[]'), FILTER_VALIDATE_IP) || $check['ip'] === null ? []
            : ['curl' => [CURLOPT_RESOLVE => [$check['host'] . ':' . $check['port'] . ':' . (str_contains($check['ip'], ':') ? '[' . $check['ip'] . ']' : $check['ip'])]]];
        try {
            $res = Http::withToken($dest['secret'])->acceptJson()->asJson()
                ->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)
                ->withOptions(['allow_redirects' => false] + $pin)
                ->post($dest['url'], $body);
        } catch (ConnectionException) {
            WebhookSends::finish($id, $dest['id'], WebhookSends::FAILED, null, 'no answer');

            return ['result' => 'failed', 'code' => null, 'reason' => ''];
        } catch (Throwable $e) {
            // The message of a transport error can hold the URL (and a token in it): the class name only.
            Log::warning('webhook: post error', ['destination' => $dest['id'], 'error' => class_basename($e)]);
            WebhookSends::finish($id, $dest['id'], WebhookSends::FAILED, null, 'no answer');

            return ['result' => 'failed', 'code' => null, 'reason' => ''];
        }

        $status = $res->status();
        $json = json_decode($res->body(), true);
        $json = is_array($json) ? $json : [];
        $ok = $res->successful() && ($dest['format'] !== 'telesms' || in_array($json['status'] ?? null, ['accepted', 'duplicate'], true));
        if ($ok) {
            WebhookSends::finish($id, $dest['id'], WebhookSends::SENT, $status, null);

            return ['result' => 'sent', 'code' => $status];
        }
        if ($dest['format'] === 'telesms' && $res->successful() && ($json['status'] ?? null) === 'ignored') {
            WebhookSends::finish($id, $dest['id'], 'skipped', $status, 'ignored');

            return ['result' => 'skipped', 'reason' => 'ignored by the receiver'];
        }
        $reason = self::reason($json);
        WebhookSends::finish($id, $dest['id'], WebhookSends::FAILED, $status, $reason);

        return ['result' => 'failed', 'code' => $status, 'reason' => $reason];
    }

    /** A string message, error or reason of a JSON answer, cleaned to plain characters and cut short; '' when none. */
    public static function reason(array $json): string
    {
        foreach (['message', 'error', 'reason'] as $k) {
            if (!is_string($json[$k] ?? null)) continue;
            $v = mb_check_encoding($json[$k], 'UTF-8') ? $json[$k] : (string) mb_scrub($json[$k], 'UTF-8');
            $v = trim((string) preg_replace('/[^A-Za-z0-9 _.,:()\-]/', '', (string) preg_replace('/\s+/u', ' ', $v)));

            return trim(mb_substr($v, 0, self::REASON_LENGTH));
        }

        return '';
    }
}
