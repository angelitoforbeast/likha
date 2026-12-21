<?php

namespace App\Services\Meta;

use App\Services\Chatbot\MessagingProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Spec 454 S-06/S-08: a page's sends straight to Meta through the server's Meta app (ChatbotProvider::for when the
 * page's chatbot.provider is meta). Every send path of the site comes here through the provider (BotcakeOutbox, the
 * Inbox, Bookings, the send pools' safety net). The messages go one by one, in order, each after a slot of the page's
 * send limit (PageSendLimiter), media by Meta's reusable attachment id (ReusableAttachments).
 *
 * Errors as the bot maps them (SendFailure): a rate limit, a 5xx, a transient error or a call that never reached Meta is
 * tried again after 2, 10, 30 and 60 s, at most 5 tries in all (none of the waits with $once, a web request). A timeout
 * (or a cut connection) is never tried again: Meta may have delivered it, so the send is unconfirmed (status sent, no
 * confirmation, the error says so) and the rest are not sent. "Reconnect the page" marks the page only after a probe
 * (MetaPages::rejected). Anything else: failed with Meta's code. Exactly one message id per message sent.
 *
 * A send has its own client ref: a message of that ref Meta already took (a retried job, a second pool) is never sent
 * again; its message id is reused. The outcome is BotcakeOutbox::outcome's shape plus message_ids, and confirmed()
 * gives the confirmation columns of the send's reply row (ChatbotReply::confirmColumns), written at once.
 */
class MetaProvider implements MessagingProvider
{
    public const NOT_SET_UP = 'Meta is not set up on this server (no Meta app).';
    public const NOT_CONNECTED = 'This page is not connected to Meta: connect it on Meta pages.';
    public const UNCONFIRMED = 'Unconfirmed: Meta did not answer in time; it may have been delivered, so it was not sent again';
    public const NOTHING = 'No message Meta can take (empty or out of shape).';

    /** The longest wait for a slot of the page's send limit, ms; past it the send goes anyway (Meta's own limit decides). */
    private const MAX_SLOT_WAIT_MS = 5000;

    private const DONE_SECONDS = 86400;

    /** @var array<string, array{status: string, message_ids: list<string>}> client ref => the send's confirmation, this process */
    private static array $confirmed = [];

    private bool $once = false;

    /** Spec 454 review: a send pool's mode, one try and no waits; a send Meta asks to wait for comes back with `retry`. */
    private bool $handBack = false;

    /** Seconds this send() has waited so far (retry and slot waits), against services.meta_app.send_max_wait_seconds. */
    private float $waited = 0.0;

    public function __construct(private GraphClient $graph, private MetaPages $pages, private PageSendLimiter $limiter)
    {
    }

    /** $once: a single try, no waits (a web request: the Inbox). */
    public function once(bool $once = true): static
    {
        $this->once = $once;

        return $this;
    }

    /**
     * For the send pools: one try, no slot or retry wait in the loop. A send stopped by the page's send limit or by a
     * retryable Meta answer (rate limit, 5xx, never reached Meta) comes back with `retry` ('slot' or 'meta') and `wait`
     * (seconds, for 'slot'); the pool hands the ticket back with a delay and sends again with the same client ref (the
     * messages Meta already took are never sent twice).
     */
    public function handBack(bool $on = true): static
    {
        $this->handBack = $on;
        $this->once = $on || $this->once;

        return $this;
    }

    public function send(string $pageName, string $pageId, string $psid, array $messages, string $clientRef, string $messagingType = self::RESPONSE): array
    {
        $app = MetaApp::current();
        if (! $app->configured()) {
            return $this->done($clientRef, ['status' => 'failed', 'error' => self::NOT_SET_UP, 'http' => null], []);
        }
        $token = $this->pages->token($pageName);
        if ($token === '') {
            return $this->done($clientRef, ['status' => 'failed', 'error' => self::NOT_CONNECTED, 'http' => null], []);
        }
        if ($this->pages->needsReconnect($pageName)) {
            return $this->done($clientRef, ['status' => 'failed', 'error' => self::said(SendFailure::RECONNECT_PAGE, null), 'http' => null], []);
        }
        $metaPageId = $this->pages->pageId($pageName) ?: $pageId;
        $type = $messagingType === self::UPDATE ? 'UPDATE' : 'RESPONSE';

        $built = [];
        foreach (array_values($messages) as $m) {
            $b = OutboundMessage::fromSite($m);
            if ($b !== null) $built[] = $b;
        }
        if ($built === []) {
            return $this->done($clientRef, ['status' => 'failed', 'error' => self::NOTHING, 'http' => null], []);
        }

        $ids = [];
        $this->waited = 0.0;
        foreach ($built as $i => $b) {
            $doneKey = 'meta-send:done:'.sha1($clientRef.':'.$i);
            $known = Cache::get($doneKey);
            if (is_string($known) && $known !== '') {
                $ids[] = $known; // Meta already took this message of this send
                continue;
            }
            $r = $this->one($app, $pageName, $metaPageId, $token, $psid, $b, $type);
            if (isset($r['slot'])) {
                // Pool mode: the page's send limit is full; nothing went out for this message.
                return ['status' => 'failed', 'error' => null, 'http' => null, 'retry' => 'slot', 'wait' => $r['slot'], 'message_ids' => $ids];
            }
            if (isset($r['mid'])) {
                $ids[] = $r['mid'];
                Cache::put($doneKey, $r['mid'], self::DONE_SECONDS);
                continue;
            }
            /** @var GraphException $e */
            $e = $r['error'];
            if (in_array($e->network, ['timeout', 'other'], true)) {
                // Meta may have it: never sent again. Sent, with no confirmation (unconfirmed), the rest kept back.
                Log::warning('Meta send: no answer', ['page' => $pageName, 'network' => $e->network, 'message' => $i + 1, 'of' => count($built)]);

                return $this->done($clientRef, ['status' => 'sent', 'error' => self::UNCONFIRMED, 'http' => null, 'unconfirmed' => true], $ids);
            }
            $reason = SendFailure::reason($e->metaCode, $e->metaSubcode);
            if ($reason === SendFailure::RECONNECT_PAGE) $this->pages->rejected($pageName, $token);
            $o = ['status' => $ids === [] ? 'failed' : 'partial', 'error' => self::said($reason, $e), 'http' => $e->httpStatus];
            if ($this->handBack && $e->isRetryable()) $o['retry'] = 'meta';
            if (!empty($r['capped'])) $o['error'] .= '; gave up: Meta asked to wait longer than ' . self::maxWait() . ' s in one send';
            if (($raw = self::raw($e)) !== null) $o['raw'] = $raw;

            return $this->done($clientRef, $o, $ids);
        }

        return $this->done($clientRef, ['status' => 'sent', 'error' => null, 'http' => 200], $ids);
    }

    /**
     * One message, tried again while Meta's answer allows it (rate limit, 5xx, transient, never reached Meta).
     *
     * @param  array{message: array<string, mixed>, timeout: int}  $b
     * @return array{mid: string}|array{error: GraphException}
     */
    private function one(MetaApp $app, string $pageName, string $metaPageId, string $token, string $psid, array $b, string $type): array
    {
        $backoff = (array) config('services.meta_app.send_backoff', [2, 10, 30, 60]);
        $max = $this->once ? 1 : max(1, (int) config('services.meta_app.send_max_attempts', 5));
        for ($attempt = 1; ; $attempt++) {
            if ($this->handBack) {
                if (($wait = $this->limiter->acquire($metaPageId)) > 0) return ['slot' => $wait / 1000];
            } else {
                $this->slot($metaPageId);
            }
            try {
                return ['mid' => ReusableAttachments::send($this->graph, $app, $metaPageId, $token, $psid, $b['message'], $b['timeout'], $type)];
            } catch (GraphException $e) {
                if (! $e->isRetryable() || $attempt >= $max) {
                    return ['error' => $e];
                }
                $wait = (int) ($backoff[min($attempt - 1, count($backoff) - 1)] ?? 60);
                if ($this->waited + $wait > self::maxWait()) {
                    Log::warning('Meta send: wait cap reached', ['page' => $pageName, 'attempt' => $attempt, 'waited_s' => $this->waited, 'code' => $e->metaCode]);

                    return ['error' => $e, 'capped' => true];
                }
                $this->waited += $wait;
                Log::info('Meta send: trying again', ['page' => $pageName, 'attempt' => $attempt, 'wait_s' => $wait, 'code' => $e->metaCode, 'network' => $e->network]);
                Sleep::for($wait)->seconds();
            } catch (Throwable $e) {
                report($e);

                return ['error' => GraphException::make('sendMessage')];
            }
        }
    }

    /** Waits for a slot of the page's send limit, at most MAX_SLOT_WAIT_MS. */
    private function slot(string $metaPageId): void
    {
        $waited = 0;
        while (($wait = $this->limiter->acquire($metaPageId)) > 0 && $waited < self::MAX_SLOT_WAIT_MS && $this->waited + $wait / 1000 <= self::maxWait()) {
            $wait = min($wait, self::MAX_SLOT_WAIT_MS - $waited);
            Sleep::for($wait)->milliseconds();
            $waited += $wait;
            $this->waited += $wait / 1000;
        }
    }

    /** services.meta_app.send_max_wait_seconds: the most one send waits in all. */
    public static function maxWait(): int
    {
        return max(0, (int) config('services.meta_app.send_max_wait_seconds', 120));
    }

    /** The words of a failure: Meta's reason as the bot says it, and Meta's code ("(#551)", read by CustomerReach). */
    public static function said(string $reason, ?GraphException $e): string
    {
        $code = $e?->metaCode !== null ? ' (#'.$e->metaCode.')'.($e->metaSubcode !== null ? ' subcode '.$e->metaSubcode : '') : '';
        if ($reason === SendFailure::UNKNOWN && $e?->metaCode === null && $e?->httpStatus !== null) $code = ' (HTTP '.$e->httpStatus.')';
        if ($e?->network === 'connect') return 'Meta could not be reached';

        return 'Meta said "'.SendFailure::text($reason).'"'.$code;
    }

    /** Meta's error, masked (GraphException), as the reply row keeps it: {"error": {code, error_subcode, message, fbtrace_id}}. */
    private static function raw(GraphException $e): ?string
    {
        if ($e->metaCode === null && $e->metaError() === null) return null;
        $err = array_filter(['code' => $e->metaCode, 'error_subcode' => $e->metaSubcode, 'message' => $e->metaMessage, 'fbtrace_id' => $e->fbtraceId], fn ($v) => $v !== null);

        return (string) json_encode(['error' => $err], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param list<string> $ids */
    private function done(string $clientRef, array $o, array $ids): array
    {
        self::$confirmed[$clientRef] = ['status' => empty($o['unconfirmed']) ? $o['status'] : null, 'message_ids' => $ids];
        if (count(self::$confirmed) > 500) self::$confirmed = array_slice(self::$confirmed, -100, null, true);
        unset($o['unconfirmed']);

        return $o + ['message_ids' => $ids];
    }

    /**
     * The confirmation columns of a direct send's reply row: confirmed now (Meta answered before the row is written),
     * with the message ids. An unconfirmed send (a timeout) has no confirmation; a failed one keeps confirmed_at empty.
     */
    public static function confirmed(?string $clientRef, string $status, \DateTimeInterface $sentAt): array
    {
        $c = $clientRef !== null ? (self::$confirmed[$clientRef] ?? null) : null;
        $out = [];
        if ($c === null) return []; // not a send of this process: nothing is claimed
        if ($c['status'] !== null) {
            $out = ['confirmed_at' => $c['status'] === 'failed' ? null : $sentAt, 'confirmed_status' => $c['status']];
        }
        if ($c['message_ids'] !== [] && \App\Models\ChatbotReply::hasLife()) {
            $out['message_ids'] = $c['message_ids']; // the model casts it (array)
        }

        return $out;
    }
}
