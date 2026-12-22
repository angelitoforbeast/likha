<?php

namespace App\Services\Chatbot;

use App\Jobs\DecidePageBlock;
use App\Jobs\SendOnBotcake;
use App\Models\BotcakeChat;
use App\Models\ChatbotReply;
use App\Models\PageSetting;
use App\Services\ChatblastSetupCheck;
use App\Services\ChatbotFields;
use App\Services\PageSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 324: what happens when a gateway send finally fails (Meta's final result after the 202, or the gateway's own answer).
 *
 * - Per message: the reply or sequence step (spec 353) is sent once on Botcake at once (afterFailure), unless its error
 *   class says no (customer side, content), the page has an active known block, the row is an Inbox send, the customer's
 *   last message is older than 24 h, or the page has no Botcake token ("cannot fall back" alert). Each Botcake attempt is
 *   its own reply row (client_ref likha-fb-<gateway reply id>-<attempt>), never two for one attempt.
 * - Per page: counted failures form a run of one error (code + subcode). Another error restarts it, only a final "sent"
 *   resets it (not the 202). switch_after failures spanning switch_minutes move the page to Botcake (condition
 *   send_failures). No-answer errors take part in the run but switch only through the watcher's no-answer rules, which keep
 *   their burst hold for outages of the gateway itself.
 * - #2022, 10/1893063 and the gateway's "held: page_restricted" (spec 353): Botcake decides. Botcake sends = a gateway-only
 *   block, counted like the rest; Botcake refuses with #2022 / "restricted" / "temporarily blocked" = a known page block
 *   (PageRestriction: until the date, or 30 min). The gateway's held answer alone never sets a known block.
 * - No answer (timeout, connect, http.5xx) and Botcake refuses the copy with a block (spec 460): often the gateway was only
 *   slow, so the block waits DOUBT_SECONDS (doubt) and is recorded unless the gateway delivered for the page since (decide).
 * - Back: one RESPONSE every probe_minutes goes through the gateway (probeGateway); return_after probes sent in a row bring
 *   the page back. The health check alone never does (it cannot see #2022).
 * - Botcake failing too: one retry after botcake_retry_seconds, then "failed on both". On a switched page, switch_after
 *   same-error Botcake failures in a row move it back when the last probe was sent, or alert "no working bot".
 *
 * The rules are rows of the reserved page "_all" (Page | Key | Value, like the AI site default): failover.enabled, the
 * numbers, one failover.rule.<id> per error class (JSON) over the seeded classes in SEED, and failover.new.<id> for a code
 * seen the first time. The alerts are rows of chatbot.auto_switch_alert of the page (the owner's feed); the switch rows that
 * the return logic reads stay as they were. Meta's and Botcake's texts are data: only codes, cut and masked text are kept.
 */
class GatewayFailover
{
    public const PROVIDER = ChatbotFields::PROVIDER;
    public const SITE_PAGE = ChatblastSetupCheck::ALL_PAGE;
    public const PREFIX = 'failover.';
    public const ALERT_KEY = 'auto_switch_alert';
    public const CONDITION = 'send_failures';
    public const PROBE_REF = 'likha-p-';
    public const FALLBACK_REF = 'likha-fb-';

    /** The classes: what each does beyond its two flags (try on Botcake, counts toward the switch). */
    public const CLASSES = [
        'customer' => 'Customer side',
        'content' => 'Content (own alert)',
        'page_block_check' => 'Botcake decides (#2022)',
        'page_block' => 'Known page block',
        'gateway' => 'Gateway or app',
        'no_answer' => 'No answer (no-answer rules switch)',
        'unknown' => 'Unknown or new',
    ];

    /**
     * The seeded classes, from the decisions of spec 324. id: "<code>.<subcode>", "<code>.any", "any.<subcode>",
     * "held.<reason>" / "unreachable.<reason>" (the gateway's own answer), timeout, connect, http.5xx, unknown (the rest).
     * @var array<string, array{0: string, 1: string, 2: bool, 3: bool}> id => [meaning, class, try on Botcake, counts]
     */
    public const SEED = [
        '2022.any' => ['Meta #2022: blocked from messaging. Botcake decides whether it is the page or only the gateway', 'page_block_check', true, true],
        '2022.1404132' => ['Gateway app blocked (Nov 13 and Nov 28-29: worked on Botcake every time)', 'page_block_check', true, true],
        '2022.1349261' => ['Gateway app blocked (worked on Botcake every time)', 'page_block_check', true, true],
        '2022.1404078' => ['Sometimes the page (Botcake: restricted until a date), sometimes only the gateway', 'page_block_check', true, true],
        '10.1893063' => ['Temporarily blocked from sending: behaves like #2022', 'page_block_check', true, true],
        'held.page_restricted' => ['Gateway held it (its page hold after one Meta refusal): Botcake decides', 'page_block_check', true, true],
        '551.any' => ["This person isn't available right now (subcodes 1545041, 1893047)", 'customer', false, false],
        '10.any' => ["#10: outside the window, or this person isn't available", 'customer', false, false],
        '10.2018278' => ['#10: outside the 24-hour window', 'customer', false, false],
        'any.2018001' => ['No matching user (customer side)', 'customer', false, false],
        'any.2018108' => ['Customer side (subcode 2018108)', 'customer', false, false],
        'unreachable.unavailable' => ['Gateway: the customer is unavailable', 'customer', false, false],
        'unreachable.window_closed' => ['Gateway: the 24-hour window is closed', 'customer', false, false],
        '100.2018047' => ['Upload attachment failure: fix the image in the flow', 'content', false, false],
        '190.any' => ['Access token expired or revoked', 'gateway', true, true],
        '200.any' => ['Permission error', 'gateway', true, true],
        'held.reconnect_needed' => ['Gateway held it: the page must be reconnected', 'gateway', true, true],
        '4.any' => ['Rate limit (app)', 'gateway', true, true],
        '32.any' => ['Rate limit (page)', 'gateway', true, true],
        '613.any' => ['Rate limit (calls)', 'gateway', true, true],
        '80006.any' => ['Rate limit (Messenger)', 'gateway', true, true],
        'timeout' => ['No answer after the request may have left: sent on Botcake even if it doubles', 'no_answer', true, true],
        'connect' => ['Could not reach the gateway (not sent)', 'no_answer', true, true],
        'http.5xx' => ['Gateway error (HTTP 5xx)', 'no_answer', true, true],
        'unknown' => ['Any other or new error', 'unknown', true, true],
    ];

    /** The numbers on the screen: [min, max]. */
    public const NUMBERS = ['switch_after' => [1, 100], 'switch_minutes' => [1, 240], 'probe_minutes' => [1, 1440], 'return_after' => [1, 50]];
    public const LABELS = ['switch_after' => 'Failures in a row (N)', 'switch_minutes' => 'Spanning at least (M, minutes)',
        'probe_minutes' => 'Gateway probe every (minutes)', 'return_after' => 'Probes sent in a row to go back'];

    /** How long a run, a probe state and a new-code count are kept (seconds). */
    private const RUN_TTL = 86400;
    private const NEW_TTL = 30 * 86400;
    /** A fallback claim outlives every retry of its job. */
    private const CLAIM_TTL = 2 * 86400;
    /** One alert of a kind per page (and detail) per this many seconds. */
    private const ALERT_TTL = 3600;
    /** The customer's last message must be this much inside the 24 h window. */
    private const WINDOW_SLACK = 60;
    /** Botcake's own words for a page block (with or without #2022). */
    private const BLOCK_TEXT = '/#2022|restricted|temporarily blocked/i';
    /** Spec 460: the failures without an answer (rule ids), and the wait before Botcake's block refusal of their copy counts. */
    private const NO_ANSWER = ['timeout', 'connect', 'http.5xx'];
    public const DOUBT_SECONDS = 60;
    /** The proof is looked for in the sends of the page up to this long after the failure (a late decision reads no more). */
    private const PROOF_SECONDS = 3600;
    /** The (page_id, sent_at) index of chatbot_replies (migration 2026_10_23_100000). */
    public const PAGE_TIME_INDEX = 'chatbot_replies_page_id_sent_at_index';

    public function __construct(private PageSettings $settings)
    {
    }

    // ---- settings and rules ----

    public static function on(): bool
    {
        try {
            $v = app(PageSettings::class)->get(\App\Support\Company::allPage(), self::PROVIDER, self::PREFIX . 'enabled');
        } catch (Throwable) {
            $v = null;
        }

        return $v === '1' || $v === '0' ? $v === '1' : (bool) config('services.gateway.failover.enabled');
    }

    /** N, M, the probe interval and the return count: the saved value, else the config default. @return array<string, int> */
    public function numbers(): array
    {
        $site = $this->site();
        $out = [];
        foreach (array_keys(self::NUMBERS) as $k) {
            $v = $site[self::PREFIX . $k] ?? null;
            $out[$k] = is_string($v) && ctype_digit($v) && (int) $v >= 1 ? (int) $v : max(1, (int) config('services.gateway.failover.' . $k));
        }

        return $out;
    }

    /** @return array<string, ?string> the chatbot rows of the reserved page (one cached read) */
    private function site(): array
    {
        try {
            return $this->settings->all(\App\Support\Company::allPage(), self::PROVIDER);
        } catch (Throwable) {
            return [];
        }
    }

    /** Every class: the seeded ones with the saved changes, and the ones added on the screen. @return array<string, array{meaning: string, class: string, botcake: bool, counts: bool, seeded: bool, changed: bool}> */
    public function rules(): array
    {
        $out = [];
        foreach (self::SEED as $id => [$meaning, $class, $botcake, $counts]) {
            $out[$id] = ['meaning' => $meaning, 'class' => $class, 'botcake' => $botcake, 'counts' => $counts, 'seeded' => true, 'changed' => false];
        }
        foreach ($this->site() as $key => $value) {
            if (!str_starts_with((string) $key, self::PREFIX . 'rule.')) continue;
            $id = substr((string) $key, strlen(self::PREFIX . 'rule.'));
            $r = json_decode((string) $value, true);
            if (!self::validId($id) || !is_array($r) || !isset(self::CLASSES[$r['class'] ?? ''])) continue;
            $out[$id] = ['meaning' => mb_substr((string) ($r['meaning'] ?? ''), 0, 200), 'class' => $r['class'], 'botcake' => (bool) ($r['botcake'] ?? false),
                'counts' => (bool) ($r['counts'] ?? false), 'seeded' => isset(self::SEED[$id]), 'changed' => true];
        }

        return $out;
    }

    /** A rule id: "<code|any>.<subcode|any>", "held.<reason>", "unreachable.<reason>", or one of the named ones. */
    public static function validId(string $id): bool
    {
        return in_array($id, ['timeout', 'connect', 'http.5xx', 'unknown'], true)
            || (bool) preg_match('/^((\d{1,7}|any)\.(\d{1,9}|any)|(held|unreachable)\.[a-z_]{1,40})$/', $id) && $id !== 'any.any';
    }

    /** "#2022 subcode 1404132", "held: page_restricted", … for a rule id. */
    public static function idLabel(string $id): array
    {
        if (preg_match('/^(held|unreachable)\.(.+)$/', $id, $m)) return [$m[1] . ':', $m[2]];
        if (!str_contains($id, '.') || $id === 'http.5xx') return [$id, ''];
        [$code, $sub] = explode('.', $id, 2);

        return [$code === 'any' ? 'any' : '#' . $code, $sub === 'any' ? 'any' : $sub];
    }

    // ---- what a failure is ----

    /**
     * A failure as the classifier reads it: Meta's code and subcode, the gateway's held/unreachable reason, the HTTP status
     * and whether it never answered (timeout: the request may have left; connect: it did not). $text and $body are data.
     * @return array{code: ?int, sub: ?int, token: ?array{0: string, 1: string}, http: int, kind: string, message: ?string}
     */
    public static function failureOf(?int $code, ?int $sub, ?string $text, int $http = 0, mixed $body = null, ?string $message = null, bool $answered = true): array
    {
        $token = null;
        foreach (['held', 'unreachable'] as $t) {
            $v = is_array($body) ? ($body[$t] ?? (($body['status'] ?? null) === $t ? ($body['reason'] ?? null) : null)) : null;
            if (!is_string($v) && $text !== null && preg_match('/\b' . $t . ':\s*([a-z_]{1,40})/i', $text, $m)) $v = $m[1];
            if (is_string($v) && preg_match('/^[a-z_]{1,40}$/i', trim($v))) {
                $token = [$t, strtolower(trim($v))];
                break;
            }
        }
        $kind = 'meta';
        if ($code === null && $token === null && !$answered) {
            // The connect phase (GatewayProvider::connectPhase, read from the error text): nothing reached the gateway.
            $kind = preg_match('/cURL error (6|7)\b|cURL error 28: ((Connection|Resolving) timed out|Failed to connect to )/i', (string) $text) ? 'connect' : 'timeout';
        }

        return ['code' => $code, 'sub' => $sub, 'token' => $token, 'http' => $http, 'kind' => $kind, 'message' => $message];
    }

    /** The failure of a gateway reply row from its error text (a job without its failure, e.g. an old one). */
    public static function failureOfRow(ChatbotReply $reply): array
    {
        $error = (string) $reply->error;
        $code = $sub = null;
        if (preg_match('/\(#(\d{1,7})\)(?:\s*subcode\s*(\d{1,9}))?/', $error, $m)) {
            $code = (int) $m[1];
            $sub = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
        }

        return self::failureOf($code, $sub, $error, (int) $reply->http, null, null, (int) $reply->http !== 0 || $code !== null);
    }

    /**
     * The class of a failure: the matching rule (code + subcode, then any code with the subcode, then the code with any
     * subcode), else "unknown" (new = no rule knew the code). key: the run key (code and subcode); label: for the screen.
     * @return array{id: string, key: string, label: string, class: string, botcake: bool, counts: bool, new: bool, new_id: ?string}
     */
    public function classify(array $f): array
    {
        $rules = $this->rules();
        $code = $f['code'] ?? null;
        $sub = $f['sub'] ?? null;
        $http = (int) ($f['http'] ?? 0);
        $newId = null;
        if (($f['token'] ?? null) !== null) {
            [$t, $r] = $f['token'];
            $id = isset($rules[$t . '.' . $r]) ? $t . '.' . $r : 'unknown';
            [$key, $label] = [$t . '-' . $r, 'Gateway ' . $t . ': ' . $r];
        } elseif ($code !== null) {
            $tries = [$code . '.' . ($sub ?? 'any'), ...($sub !== null ? ['any.' . $sub] : []), $code . '.any'];
            $id = collect($tries)->first(fn ($t) => isset($rules[$t])) ?? 'unknown';
            if ($id === 'unknown') $newId = $code . '.' . ($sub ?? 'any');
            [$key, $label] = [$code . ($sub !== null ? '-' . $sub : ''), 'Meta #' . $code . ($sub !== null ? ' subcode ' . $sub : '')];
        } elseif (in_array($f['kind'] ?? 'meta', ['timeout', 'connect'], true)) {
            $id = $f['kind'];
            [$key, $label] = [$id, $id === 'timeout' ? 'Gateway did not answer (timeout)' : 'Could not reach the gateway'];
        } else {
            $id = $http >= 500 ? 'http.5xx' : 'unknown';
            [$key, $label] = ['http-' . $http, 'HTTP ' . $http];
        }
        $r = $rules[$id] ?? $rules['unknown'];

        return ['id' => $id, 'key' => $key, 'label' => $label, 'class' => $r['class'], 'botcake' => $r['botcake'], 'counts' => $r['counts'],
            'new' => $newId !== null, 'new_id' => $newId];
    }

    /** Meta's explanation, as data: cut to 200 characters with long digit runs (ids) masked. */
    public static function mask(?string $text): ?string
    {
        if ($text === null || trim($text) === '') return null;

        return mb_substr(trim((string) preg_replace('/\d{5,}/', '[id]', preg_replace('/\s+/u', ' ', $text))), 0, 200);
    }

    // ---- per message: the Botcake fallback ----

    /**
     * A gateway reply that finally failed ($reply: its row; $f: failureOf). Notes a new code, raises the content and block
     * alerts, and sends the reply once on Botcake when its class says so: in this run when $sync (the flow's send, which
     * then sees the Botcake result), else on the chatbot queue (send_status: the gateway-event worker never waits on
     * Botcake). @return ?array the Botcake outcome when it was sent in this run
     */
    public function afterFailure(ChatbotReply $reply, array $f, bool $sync = false): ?array
    {
        if (!$this->wants($reply, $f)) return null;
        if ($sync) return $this->attempt($reply, 1, $f);
        SendOnBotcake::dispatch((int) $reply->id, 1, $f);

        return null;
    }

    /**
     * Spec 361: afterFailure for the botcake:send-pool, which never waits on Botcake: the same notes, alerts and checks,
     * then Botcake attempt 1 claimed (begin) for the pool to send in the page's Botcake lane. The pool hands Botcake's
     * answer to finish(). @return ?array the attempt (begin), or null when nothing goes on Botcake
     */
    public function fallback(ChatbotReply $reply, array $f): ?array
    {
        return $this->wants($reply, $f) ? $this->begin($reply, 1, $f) : null;
    }

    /** afterFailure up to the Botcake try: true = the reply goes on Botcake. */
    private function wants(ChatbotReply $reply, array &$f): bool
    {
        if (!self::on()) return false;
        $page = BotcakeChat::pageMap()[(string) $reply->page_id] ?? null;
        if ($page === null) return false;
        $f += ['code' => null, 'sub' => null, 'token' => null, 'http' => 0, 'kind' => 'meta', 'message' => null];
        // A probe that failed: the probes in a row start over (the reply itself still goes on Botcake below).
        if (str_starts_with((string) $reply->client_ref, self::PROBE_REF) && Gateways::valid($reply->via)) $this->probed($page, (string) $reply->via, (int) $reply->id, false);
        $c = $this->classify($f);
        if ($c['new']) $this->noteNew($c, $page, $f['message']);
        if ($c['class'] === 'content') {
            $where = $reply->flow_id !== null ? 'flow #' . $reply->flow_id . ' step ' . $reply->node_id : 'step ' . $reply->node_id;
            $this->alert($page, 'upload_failure', $c['label'] . ': Meta could not send the attachment of ' . $where . '. Fix the image in the flow.',
                ['flow_id' => $reply->flow_id, 'node_id' => $reply->node_id], (string) $reply->flow_id . ':' . $reply->node_id);
            return false;
        }
        if ($c['class'] === 'page_block') {
            // Spec 353: the gateway's held answer is never a known block by itself, even under a saved page_block rule.
            if (($f['token'][0] ?? null) !== 'held') $this->knownBlock($page, (string) $reply->page_id, $c['label'], (string) $reply->error);
            return false;
        }
        if (!$c['botcake'] || $this->blocked((string) $reply->page_id)) return false;
        if (($why = $this->noFallback($reply, $page)) !== null) {
            if ($why === BotcakeOutbox::NO_TOKEN) {
                $this->alert($page, 'cannot_fall_back', 'Cannot fall back to Botcake: the page has no Botcake token (' . $c['label'] . ')');
                // Nobody can tell a page block from a gateway-only one here: the gateway's #2022 holds the follow-ups, as before.
                if ($c['class'] === 'page_block_check') app(PageRestriction::class)->note((int) $reply->page_id, 'failed', (string) $reply->error);
            }
            Log::info('gateway failover: no Botcake try', ['page' => $page, 'reply_id' => $reply->id, 'reason' => $why, 'error' => $c['key']]);
            return false;
        }
        return true;
    }

    /** Why the reply cannot be sent on Botcake, or null. */
    private function noFallback(ChatbotReply $reply, string $page): ?string
    {
        // An Inbox send (manual) is a person's, who sees the error. Spec 353: a sequence step is a bot send, like a reply.
        if ($reply->kind !== 'send') return 'not a bot send';
        if (!ctype_digit((string) $reply->psid)) return 'no customer';
        if (trim((string) $this->settings->get($page, 'botcake', 'token')) === '') return BotcakeOutbox::NO_TOKEN;
        // Never a send outside the 24 h window: the customer's last message, a minute inside it.
        $last = BotcakeChat::where('page_id', (string) $reply->page_id)->where('psid', (string) $reply->psid)->max('received_at');
        if ($last === null || \Carbon\Carbon::parse($last)->lt(now()->subDay()->addSeconds(self::WINDOW_SLACK))) return 'outside the 24 h window';

        return null;
    }

    /**
     * Botcake attempt $n of the gateway reply: its own row (client_ref likha-fb-<id>-<n>). Claimed once (cache) and never
     * when the row exists, so a retried job or a repeated send_status never sends twice. Botcake's verdict: sent → the
     * reply is delivered (a pending wait question counts as asked) and a #2022 is a gateway-only block (counted); refused
     * with a block → a known page block (after a no-answer failure: decided later, doubt); a customer-side error → nothing
     * more; else one retry, then "failed on both".
     * @return ?array the Botcake outcome, or null when nothing was sent
     */
    public function attempt(ChatbotReply $reply, int $n, ?array $f = null): ?array
    {
        $a = $this->begin($reply, $n, $f);
        if ($a === null) return null;
        $o = (new BotcakeProvider($this->settings))->send($a['page'], (string) $reply->page_id, (string) $reply->psid, $a['content'], $a['ref'], ForbeastWatch::replyType($reply));

        return $this->finish($reply, $a, $o);
    }

    /**
     * Attempt $n before its Botcake send (spec 361 split, for the pool): the checks and the claim. null = nothing to send.
     * @return ?array{page: string, ref: string, n: int, f: array, c: array, content: array}
     */
    public function begin(ChatbotReply $reply, int $n, ?array $f = null): ?array
    {
        if (!self::on()) return null;
        $page = BotcakeChat::pageMap()[(string) $reply->page_id] ?? null;
        if ($page === null) return null;
        $ref = self::FALLBACK_REF . $reply->id . '-' . $n;
        if (!Cache::add('gateway-failover:claim:' . $ref, 1, self::CLAIM_TTL) || ChatbotReply::where('client_ref', $ref)->exists()) return null;
        if ($this->blocked((string) $reply->page_id) || $this->noFallback($reply, $page) !== null) return null;
        $f ??= self::failureOfRow($reply);
        $c = $this->classify($f + ['code' => null, 'sub' => null, 'token' => null, 'http' => 0, 'kind' => 'meta']);

        return ['page' => $page, 'ref' => $ref, 'n' => $n, 'f' => $f, 'c' => $c, 'content' => (array) $reply->content];
    }

    /** Attempt $a (begin) after Botcake's answer $o: its row and Botcake's verdict, as attempt() describes. @return array the outcome */
    public function finish(ChatbotReply $reply, array $a, array $o): array
    {
        ['page' => $page, 'ref' => $ref, 'n' => $n, 'f' => $f, 'c' => $c, 'content' => $content] = $a;
        $gw = (string) $reply->via;
        $refused = $o['status'] !== 'sent' && preg_match(self::BLOCK_TEXT, (string) $o['error']);
        // Spec 460: the gateway did not answer, which says nothing about the page: its deliveries settle Botcake's refusal.
        $doubt = $refused && $c['class'] === 'no_answer' && in_array($c['id'], self::NO_ANSWER, true) && Gateways::valid($gw) && ChatbotReply::hasConfirm();
        BotcakeOutbox::record((int) $reply->page_id, (int) $reply->psid, $reply->chat_id, $reply->flow_id, (string) $reply->node_id, 'send', $content,
            $o['status'], $o['error'], $o['http'] ?? null, $o['raw'] ?? null, null, ChatbotProvider::BOTCAKE, $ref, restriction: !$doubt);
        Log::info('gateway failover: sent on Botcake', ['page' => $page, 'reply_id' => $reply->id, 'attempt' => $n, 'status' => $o['status'], 'error' => $c['key']]);
        if ($o['status'] === 'sent') {
            $this->asked($reply);
            if ($c['class'] === 'page_block_check' && $n === 1) $this->countIfActive($page, $gw, $c);
            return $o;
        }
        $error = (string) $o['error'];
        if ($doubt) {
            $this->doubt($page, $reply, $c['label'], $error);
            return $o;
        }
        if ($refused) {
            $this->knownBlock($page, (string) $reply->page_id, $c['label'], $error);
            return $o;
        }
        [$bcode, $bsub] = self::codeIn($error, $o['raw'] ?? null);
        if ($this->classify(self::failureOf($bcode, $bsub, $error, (int) ($o['http'] ?? 0)))['class'] === 'customer') return $o;
        // Botcake failed for another reason: the gateway's failure stands (not proven a page block).
        if ($c['class'] === 'page_block_check' && $n === 1) $this->countIfActive($page, $gw, $c);
        if ($n === 1) {
            SendOnBotcake::dispatch((int) $reply->id, 2, $f)->delay(max(1, (int) config('services.gateway.failover.botcake_retry_seconds')));
            return $o + ['retried' => true];
        }
        $this->alert($page, 'failed_both', 'Failed on both: ' . Gateways::label($gw) . ' (' . $c['label'] . ') and Botcake (' . mb_substr($error, 0, 120) . ')',
            ['reply_id' => (int) $reply->id], (string) $c['key']);

        return $o;
    }

    /** Spec 460: the window's claim, per gateway and page id (two companies may have a page of the same name); ":last" = its note. */
    private static function doubtKey(ChatbotReply $reply): string
    {
        return 'gateway-failover:doubt:' . $reply->via . ':' . $reply->page_id;
    }

    /**
     * Spec 460: Botcake refused the copy of an unanswered reply with a block. One decision per page, gateway and window
     * (DOUBT_SECONDS); the refusals that come while it waits only leave their note: the last reply, and the refusal with a
     * date when one had it. No query here: a slow gateway brings many of these at once. A decision that cannot be queued:
     * the block at once (the safe side).
     */
    private function doubt(string $page, ChatbotReply $reply, string $label, string $error): void
    {
        $key = self::doubtKey($reply);
        $was = Cache::get($key . ':last')['error'] ?? null;
        if ($was !== null && PageRestriction::untilFrom($error) === null && PageRestriction::untilFrom($was) !== null) $error = $was;
        // The note before the claim: decide() lets go of the claim before it reads the note, so no refusal falls between.
        Cache::put($key . ':last', ['id' => (int) $reply->id, 'label' => $label, 'error' => $error], 10 * self::DOUBT_SECONDS);
        if (!Cache::add($key, 1, self::DOUBT_SECONDS)) return;
        try {
            DecidePageBlock::dispatch((int) $reply->id, $label, $error)->delay(self::DOUBT_SECONDS);
        } catch (Throwable $e) {
            report($e);
            Cache::forget($key);
            $this->knownBlock($page, (string) $reply->page_id, $label, Cache::pull($key . ':last')['error'] ?? $error);
        }
    }

    /**
     * Spec 460, after the wait. Meta refused the reply itself on the gateway too (460-1), or the gateway delivered nothing for
     * the page since the reply failed: the block of Botcake's refusal is recorded as at once. Else it is not a page block and
     * nothing is recorded. A page under a block by now is left as it is. Safe to run twice or late, or again after an error:
     * the note is let go of only at the end.
     */
    public function decide(ChatbotReply $reply, string $label, string $error): void
    {
        $page = BotcakeChat::pageMap()[(string) $reply->page_id] ?? null;
        if ($page === null) return;
        $key = self::doubtKey($reply);
        Cache::forget($key);
        $last = Cache::get($key . ':last') ?? ['id' => (int) $reply->id, 'label' => $label, 'error' => $error];
        if (!$this->blocked((string) $reply->page_id)) {
            if ($this->refusedByMeta($reply) || !$this->delivering($reply)) {
                $this->knownBlock($page, (string) $reply->page_id, $label, $last['error']);
            } else {
                Log::info('gateway failover: no page block, the gateway delivers', ['page' => $page, 'reply_id' => $reply->id, 'error' => $label]);
                // A later refusal of the window: the page may be blocked since then.
                $later = $last['id'] !== (int) $reply->id ? ChatbotReply::find($last['id']) : null;
                if ($later !== null && $this->refusedByMeta($later)) {
                    $this->knownBlock($page, (string) $reply->page_id, $last['label'], $last['error']);
                } elseif ($later !== null && !$this->delivering($later)) {
                    // No delivery followed it: its own wait. A newer refusal meanwhile has its own decision, which covers this one.
                    if (in_array(Cache::get($key . ':last'), [null, $last], true)) $this->doubt($page, $later, $last['label'], $last['error']);
                    return;
                }
            }
        }
        // Only the note read above: a refusal that came meanwhile keeps its own.
        if (Cache::get($key . ':last') === $last) Cache::forget($key . ':last');
    }

    /** Spec 460-1: the unanswered reply ended failed at the gateway with a page block: both routes refused the same message. */
    private function refusedByMeta(ChatbotReply $reply): bool
    {
        return $reply->confirmed_status === 'failed' && in_array($this->classify(self::failureOfRow($reply))['class'], ['page_block_check', 'page_block'], true);
    }

    /** The unanswered reply itself got its final "sent", or a bot send of its page through the same gateway did since it failed. */
    private function delivering(ChatbotReply $reply): bool
    {
        return $reply->confirmed_status === 'sent' || self::deliveredSince((int) $reply->page_id, (string) $reply->via, $reply->sent_at)->exists();
    }

    /**
     * The bot sends of the page through gateway $gw that Meta took (or echoed) at or after $since. Bounded to the page and to
     * the sends from ANSWER_LAG_SECONDS before $since (accepted earlier, delivered after it) to PROOF_SECONDS after it.
     */
    public static function deliveredSince(int $pageId, string $gw, CarbonInterface $since): Builder
    {
        $at = $since->format('Y-m-d H:i:s');

        return SweepLimit::useIndex(DB::table('chatbot_replies'), 'chatbot_replies', self::PAGE_TIME_INDEX)->where('page_id', $pageId)
            ->whereBetween('sent_at', [$since->copy()->subSeconds(ReplyLife::ANSWER_LAG_SECONDS)->format('Y-m-d H:i:s'), $since->copy()->addSeconds(self::PROOF_SECONDS)->format('Y-m-d H:i:s')])
            ->where('via', $gw)->where('kind', 'send')->where('confirmed_status', 'sent')
            ->where(fn ($q) => $q->where('confirmed_at', '>=', $at)->when(ChatbotReply::hasLife(), fn ($w) => $w->orWhere('echoed_at', '>=', $at)));
    }

    /** Meta's code and subcode in a Botcake answer: the raw body, else the "(#code)" in the text. @return array{0: ?int, 1: ?int} */
    private static function codeIn(string $error, ?string $raw): array
    {
        [$code, $sub] = ForbeastWatch::metaCode(is_string($raw) ? json_decode($raw, true) : null);
        if ($code === null && preg_match('/\(#(\d{1,7})\)/', $error, $m)) $code = (int) $m[1];

        return [$code, $sub];
    }

    /** The question the run waits on was delivered after all (Botcake): the next message is its answer again. */
    private function asked(ChatbotReply $reply): void
    {
        try {
            if ($reply->flow_id === null || !ctype_digit((string) $reply->psid)) return;
            $fields = new CustomerFields((int) $reply->page_id, (int) $reply->psid);
            if ($fields->get(CustomerFields::WAIT_UNSENT) === $reply->flow_id . ':' . $reply->node_id) $fields->clear(CustomerFields::WAIT_UNSENT);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The page is under a known block now (PageRestriction): no Botcake try, nothing counted, no move to the gateway. */
    public function blocked(string $pageId): bool
    {
        return app(PageRestriction::class)->until($pageId) !== null;
    }

    /** Botcake (or a saved page_block rule of a Meta code) said the page is blocked: the block, and one alert per block. */
    private function knownBlock(string $page, string $pageId, string $label, string $error): void
    {
        app(PageRestriction::class)->block($pageId, $error);
        $until = app(PageRestriction::class)->until($pageId);
        $when = $until?->format('Y-m-d H:i');
        $this->alert($page, 'page_block', 'Known page block (' . $label . '): Meta restricted the page' . ($until !== null && (string) $this->settings->get($page, PageRestriction::PROVIDER, PageRestriction::BY_KEY) === PageRestriction::BY_DATE
            ? ' until ' . $when : '; tried again after ' . PageRestriction::PROBE_MINUTES . ' min') . '. Follow-ups are held.', ['until' => $when], (string) $when);
    }

    // ---- per page: the run and the switch ----

    private function runKey(string $page, string $gw, string $what = 'run'): string
    {
        return 'gateway-failover:' . $what . ':' . $gw . ':' . sha1($this->settings->pageKey($page));
    }

    /** The current run of the page on a gateway: key, count, first, last (unix); [] when none. */
    public function run(string $page, string $gw): array
    {
        $r = Cache::get($this->runKey($page, $gw));

        return is_array($r) ? $r : [];
    }

    /** Counts $c on the page's run when the page is on that gateway now. */
    private function countIfActive(string $page, string $gw, array $c): void
    {
        if (ChatbotProvider::name($page) === ChatbotProvider::GATEWAY && Gateways::valid($gw) && Gateways::active($page) === $gw) $this->count($page, $gw, $c);
    }

    /**
     * One counted failure of the page on gateway $gw ($c: classify). The same error adds to the run, another restarts it.
     * switch_after failures spanning switch_minutes move the page (send_failures). The no-answer errors only keep the run's
     * key: their switch stays with the watcher's no-answer rules and burst hold.
     */
    public function count(string $page, string $gw, array $c, ?string $message = null): void
    {
        if (!$c['counts']) return;
        // A #2022 on a page under a known block is that block, never a count.
        if ($c['class'] === 'page_block_check' && $this->blocked(trim((string) $this->settings->get($page, 'botcake', 'page_id')))) return;
        $now = now()->getTimestamp();
        $run = $this->locked($page, function () use ($page, $gw, $c, $now) {
            $r = $this->run($page, $gw);
            $r = ($r['key'] ?? null) === $c['key'] ? ['count' => (int) $r['count'] + 1, 'last' => $now] + $r
                : ['key' => $c['key'], 'label' => $c['label'], 'count' => 1, 'first' => $now, 'last' => $now];
            Cache::put($this->runKey($page, $gw), $r, self::RUN_TTL);

            return $r;
        });
        if ($c['class'] === 'no_answer') return;
        $n = $this->numbers();
        if ($run['count'] < $n['switch_after'] || $now - (int) $run['first'] < $n['switch_minutes'] * 60) return;
        $minutes = intdiv($now - (int) $run['first'], 60);
        app(ForbeastWatch::class)->switch($page, self::CONDITION, $run['label'] . ': ' . $run['count'] . ' failed in a row over ' . $minutes . ' min', [],
            ['failures' => (int) $run['count'], 'failure_key' => $run['key'], 'first_at' => now()->setTimestamp((int) $run['first'])->toIso8601String()]
            + (($m = self::mask($message)) !== null ? ['meta_message' => $m] : []), $gw);
        if (ChatbotProvider::name($page) !== ChatbotProvider::BOTCAKE) return;
        Cache::forget($this->runKey($page, $gw));
        // The first probe waits a whole interval: the gateway just failed.
        Cache::put($this->runKey($page, $gw, 'probe-at'), $now, self::RUN_TTL);
        Cache::forget($this->runKey($page, '', 'probes'));
        $this->burst('burst', $page, $run['key'], $run['label'], 'pages switched to Botcake on ' . $run['label']);
    }

    /** A final "sent" of the page on the gateway (send_status): the run is over. A probe counts toward the return. */
    public function delivered(object $reply): void
    {
        if (!self::on()) return;
        $page = BotcakeChat::pageMap()[(string) $reply->page_id] ?? null;
        if ($page === null || !Gateways::valid($reply->via ?? null)) return;
        if (str_starts_with((string) ($reply->client_ref ?? ''), self::PROBE_REF)) {
            $this->probed($page, (string) $reply->via, (int) $reply->id, true);
            return;
        }
        Cache::forget($this->runKey($page, (string) $reply->via));
    }

    /**
     * burst_pages pages or more on one error within burst_minutes: one alert naming them (the later pages join without a
     * new alert). @return bool true when the page is part of such a burst
     */
    private function burst(string $kind, string $page, string $key, string $label, string $what): bool
    {
        $size = (int) config('services.gateway.auto_switch.burst_pages');
        if ($size <= 0) return false;
        $window = max(1, (int) config('services.gateway.failover.burst_minutes')) * 60;
        $now = now()->getTimestamp();
        $list = $this->locked('_burst:' . $kind, function () use ($kind, $key, $page, $now, $window) {
            $k = 'gateway-failover:' . $kind . ':' . sha1($key);
            $list = array_filter((array) Cache::get($k), fn ($at) => (int) $at > $now - $window);
            $list[$page] = $now;
            Cache::put($k, $list, $window);

            return $list;
        });
        if (count($list) < $size) return false;
        if (Cache::add('gateway-failover:' . $kind . '-alert:' . sha1($key), 1, $window)) {
            $this->alert($page, $kind, count($list) . ' ' . $what . ' within ' . intdiv($window, 60) . ' min (' . $label . ')',
                ['page_count' => count($list), 'pages' => array_slice(array_keys($list), 0, 50), 'failure_key' => $key], $key, true);
        }

        return true;
    }

    // ---- back: the probe ----

    /**
     * The gateway to send this RESPONSE through as a probe, or null: the page is on Botcake because of send_failures and
     * nobody changed its provider or gateway since, it has no active known block, the gateway is set up and the page's
     * token there works, and the last probe (or the switch) is probe_minutes old. One per interval (an atomic claim).
     */
    public function probeGateway(string $page): ?string
    {
        if (!self::on() || ChatbotProvider::name($page) !== ChatbotProvider::BOTCAKE) return null;
        [$event, $e] = $this->lastSendSwitch($page);
        if ($event === null) return null;
        $gw = Gateways::valid($e['gateway'] ?? null) ? (string) $e['gateway'] : Gateways::active($page);
        if (!Gateways::setUp($gw) || !app(ForbeastPageSetup::class)->on($gw)->ready($page)) return null;
        if ($this->blocked(trim((string) $this->settings->get($page, 'botcake', 'page_id')))) return null;
        $every = $this->numbers()['probe_minutes'] * 60;
        $now = now()->getTimestamp();
        $since = (int) (Cache::get($this->runKey($page, $gw, 'probe-at')) ?? $event->created_at?->getTimestamp() ?? 0);
        if ($now - $since < $every) return null;
        // Two replies at once: one probe (the claim is per interval).
        if (!Cache::add($this->runKey($page, $gw, 'probe-claim') . ':' . intdiv($now, $every), 1, $every)) return null;
        Cache::put($this->runKey($page, $gw, 'probe-at'), $now, self::RUN_TTL);

        return $gw;
    }

    /**
     * The watcher's last switch of the page when it is a send_failures move to Botcake that no person changed since
     * (held, cannot-switch, recovered and send-lag rows are skipped, like ForbeastWatch's own return). @return array{0: ?PageSetting, 1: array}
     */
    public function lastSendSwitch(string $page): array
    {
        // Every Botcake reply asks this: the page's active auto_switch row (cached) settles the usual case without a query.
        // Only a send_failures switch, or a row that the search below skips over, needs the rows.
        $active = json_decode((string) $this->settings->get($page, ChatbotFields::PROVIDER, ForbeastWatch::KEY), true);
        $result = is_array($active) ? ($active['result'] ?? null) : null;
        if (!($result === ForbeastWatch::SWITCHED && ($active['condition'] ?? null) === self::CONDITION)
            && !in_array($result, [ForbeastWatch::HELD, ForbeastWatch::CANNOT, ForbeastWatch::RECOVERED, ForbeastSendHealth::ALARM, ForbeastSendHealth::RECOVERED], true)) return [null, []];
        $rows = fn (string $key) => $this->settings->pageQuery($page)->where('provider', ChatbotFields::PROVIDER)->where('key', $key);
        $event = $rows(ForbeastWatch::KEY)->orderByDesc('id')->limit(20)->get()
            ->first(fn ($s) => !ForbeastWatch::alarm($s) && !in_array(json_decode((string) $s->plainValue(), true)['result'] ?? null, [ForbeastWatch::HELD, ForbeastWatch::CANNOT, ForbeastWatch::RECOVERED], true));
        $e = $event !== null ? json_decode((string) $event->plainValue(), true) : null;
        if (!is_array($e) || ($e['result'] ?? null) !== ForbeastWatch::SWITCHED || ($e['to'] ?? null) !== ChatbotProvider::BOTCAKE || ($e['condition'] ?? null) !== self::CONDITION) return [null, []];
        foreach (['provider', Gateways::KEY] as $key) {
            $row = $rows($key)->where('active', true)->orderByDesc('id')->first(['id']);
            if ($row !== null && $row->id > $event->id) return [null, []];
        }

        return [$event, $e];
    }

    /** The probe state of the page: ok = probes sent in a row, ids, last (ok | failed | null). */
    public function probes(string $page): array
    {
        $s = Cache::get($this->runKey($page, '', 'probes'));

        return (is_array($s) ? $s : []) + ['ok' => 0, 'ids' => [], 'last' => null];
    }

    /** A probe's final result: return_after sent in a row bring the page back; a failure starts over. */
    public function probed(string $page, string $gw, int $replyId, bool $ok): void
    {
        $s = $this->locked($page, function () use ($page, $replyId, $ok) {
            $s = $this->probes($page);
            $s = $ok ? ['ok' => $s['ok'] + 1, 'ids' => [...$s['ids'], $replyId], 'last' => 'ok'] : ['ok' => 0, 'ids' => [], 'last' => 'failed'];
            Cache::put($this->runKey($page, '', 'probes'), $s, self::RUN_TTL);

            return $s;
        });
        if (!$ok || $s['ok'] < $this->numbers()['return_after'] || $this->lastSendSwitch($page)[0] === null) return;
        $this->back($page, $gw, 'probe', 'back on ' . Gateways::label($gw) . ' after ' . $s['ok'] . ' probes sent in a row', ['probes' => $s['ids']]);
    }

    private function back(string $page, string $gw, string $condition, string $error, array $fields): void
    {
        if (!app(ForbeastWatch::class)->moveBack($page, $gw, $condition, $error, $fields)) return;
        Cache::forget($this->runKey($page, '', 'probes'));
        Cache::forget($this->runKey($page, '', 'botcake-run'));
        Cache::forget($this->runKey($page, $gw));
    }

    // ---- Botcake failing on a switched page ----

    /**
     * A Botcake send of a page that the watcher moved for send_failures ($o: the outcome). switch_after same-error Botcake
     * failures in a row: back to the gateway when its last probe was sent, else one "no working bot" alert; burst_pages
     * pages at once on one error = no move, one alert. Customer-side errors and blocks neither count nor break the run.
     */
    public function botcakeResult(string $page, array $o): void
    {
        if (!self::on() || $this->lastSendSwitch($page)[0] === null) return;
        $key = $this->runKey($page, '', 'botcake-run');
        if ($o['status'] === 'sent') {
            Cache::forget($key);
            return;
        }
        $error = (string) $o['error'];
        if (preg_match(self::BLOCK_TEXT, $error)) return;
        [$code, $sub] = self::codeIn($error, $o['raw'] ?? null);
        $c = $this->classify(self::failureOf($code, $sub, $error, (int) ($o['http'] ?? 0)));
        if (in_array($c['class'], ['customer', 'content'], true)) return;
        $run = $this->locked($page, function () use ($key, $c) {
            $r = Cache::get($key);
            $r = is_array($r) && ($r['key'] ?? null) === $c['key'] ? ['count' => (int) $r['count'] + 1] + $r : ['key' => $c['key'], 'label' => $c['label'], 'count' => 1];
            Cache::put($key, $r, self::RUN_TTL);

            return $r;
        });
        if ($run['count'] < $this->numbers()['switch_after']) return;
        if ($this->burst('botcake_burst', $page, $run['key'], $run['label'], 'pages failing on Botcake with ' . $run['label'] . ' (no page moved)')) return;
        [, $e] = $this->lastSendSwitch($page);
        $gw = Gateways::valid($e['gateway'] ?? null) ? (string) $e['gateway'] : Gateways::active($page);
        $probe = $this->probes($page)['last'];
        if ($probe === 'ok' && !$this->blocked(trim((string) $this->settings->get($page, 'botcake', 'page_id')))) {
            $this->back($page, $gw, 'botcake_failures', 'Botcake failed ' . $run['count'] . ' in a row (' . $run['label'] . '); the last ' . Gateways::label($gw) . ' probe was sent', []);
            return;
        }
        $this->alert($page, 'no_working_bot', 'No working bot for this page: Botcake failed ' . $run['count'] . ' in a row (' . $run['label'] . '), and the last '
            . Gateways::label($gw) . ' probe ' . ($probe === 'failed' ? 'failed' : 'has not run yet'), [], $run['key']);
    }

    // ---- new codes and alerts ----

    /** A code no rule knows: counted, and the first sighting is kept (first page, time, Meta's text) with one alert. */
    private function noteNew(array $c, string $page, ?string $message): void
    {
        $id = (string) $c['new_id'];
        $countKey = 'gateway-failover:new-count:' . $id;
        Cache::add($countKey, 0, self::NEW_TTL);
        Cache::increment($countKey);
        $key = self::PREFIX . 'new.' . $id;
        if (!self::validId($id) || !Cache::add('gateway-failover:new-seen:' . $id, 1, self::NEW_TTL) || $this->settings->get(\App\Support\Company::allPage(), self::PROVIDER, $key) !== null) return;
        try {
            $this->settings->set(\App\Support\Company::allPage(), self::PROVIDER, $key, json_encode(['page' => $page, 'at' => now()->toIso8601String(), 'message' => self::mask($message)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), false, null, true);
        } catch (Throwable $e) {
            report($e);
        }
        $this->alert($page, 'new_code', 'New error ' . str_replace('Meta ', '', $c['label']) . ' first seen on this page (tried on Botcake, counted). Name it on /chatbot/failover.', ['code_id' => $id]);
    }

    /** The codes seen for the first time that no rule names yet. @return array<int, array{id: string, label: string, page: string, at: ?string, message: ?string, count: int}> */
    public function newCodes(): array
    {
        $rules = $this->rules();
        $out = [];
        foreach ($this->site() as $key => $value) {
            if (!str_starts_with((string) $key, self::PREFIX . 'new.')) continue;
            $id = substr((string) $key, strlen(self::PREFIX . 'new.'));
            if (isset($rules[$id])) continue;
            $v = json_decode((string) $value, true);
            [$code, $sub] = self::idLabel($id);
            $out[] = ['id' => $id, 'label' => $code . ($sub !== '' && $sub !== 'any' ? ' subcode ' . $sub : ''), 'page' => (string) ($v['page'] ?? ''),
                'at' => $v['at'] ?? null, 'message' => $v['message'] ?? null, 'count' => (int) Cache::get('gateway-failover:new-count:' . $id, 0)];
        }

        return $out;
    }

    /**
     * One alert row (chatbot.auto_switch_alert of the page, the owner's feed), at most once per ALERT_TTL per page, kind and
     * detail ($detail); $site: once per detail for the whole site (a burst).
     */
    public function alert(string $page, string $kind, string $error, array $extra = [], string $detail = '', bool $site = false): void
    {
        $who = $site ? '' : sha1($this->settings->pageKey($page));
        if (!Cache::add('gateway-failover:alert:' . $kind . ':' . $who . ':' . sha1($detail), 1, self::ALERT_TTL)) return;
        Log::warning('gateway failover: ' . $kind, ['page' => $page, 'error' => $error]);
        try {
            $this->settings->set($page, self::PROVIDER, self::ALERT_KEY, json_encode(['alert' => $kind, 'error' => mb_substr($error, 0, 200), 'at' => now()->toIso8601String()] + $extra,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), false, null, true);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** $fn under the page's failover lock (many workers count at once). */
    private function locked(string $page, callable $fn): mixed
    {
        try {
            return Cache::lock('gateway-failover:lock:' . sha1($this->settings->pageKey($page)), 10)->block(3, $fn);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $fn(); // a busy lock never stops a send
        }
    }

    /** A probe's client_ref (the gateway takes up to 100 characters). */
    public static function probeRef(): string
    {
        return self::PROBE_REF . Str::ulid();
    }
}
