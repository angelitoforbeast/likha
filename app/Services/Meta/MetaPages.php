<?php

namespace App\Services\Meta;

use App\Services\Chatbot\ChatbotProvider;
use App\Services\PageSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Spec 454: a page's connection to the server's Meta app, as page settings rows (no table):
 *
 * - meta.page_id: the page's Meta page id (the page map finds a meta page by it, BotcakeChat::pageMap);
 * - meta.token: the page token, encrypted (PageSettings::SECRET_KEYS);
 * - meta.token_status: ok | reconnect_needed (spec 068's rule: marked only after a read-only probe also fails);
 * - meta.connected_by / meta.fb_user: the site user and the app-scoped Facebook user who connected it (the deauthorize
 *   callback wipes that Facebook user's tokens);
 * - meta.comments: ok | no_permission, from the last comment call.
 *
 * All system keys: only the connect flow and the senders write them.
 */
class MetaPages
{
    public const PROVIDER = 'meta';
    public const OK = 'ok';
    public const RECONNECT = 'reconnect_needed';
    /** The source of the rows the connect flow writes (PageSettings source column). */
    public const SOURCE = 'meta-connect';
    /** Spec 068: how long one probe's answer stands for a page; refused calls inside it make no probe. */
    private const PROBE_SECONDS = 60;

    public function __construct(private PageSettings $settings)
    {
    }

    /** The page's Meta page id: meta.page_id, else the page's botcake.page_id (the site's Facebook page id). */
    public function pageId(string $page): string
    {
        $id = trim((string) $this->settings->get($page, self::PROVIDER, 'page_id'));

        return $id !== '' ? $id : trim((string) $this->settings->get($page, 'botcake', 'page_id'));
    }

    public function token(string $page): string
    {
        return trim((string) $this->settings->get($page, self::PROVIDER, 'token'));
    }

    public function status(string $page): ?string
    {
        $s = trim((string) $this->settings->get($page, self::PROVIDER, 'token_status'));

        return $s === '' ? null : $s;
    }

    /** Meta refused this page's token and a probe confirmed it: no call is made until a reconnect. */
    public function needsReconnect(string $page): bool
    {
        return $this->status($page) === self::RECONNECT;
    }

    /** The page sends and receives through the server's Meta app: provider meta, the app set up, a token that works. */
    public function connected(string $page): bool
    {
        return ChatbotProvider::name($page) === ChatbotProvider::META && $this->token($page) !== '' && !$this->needsReconnect($page);
    }

    /**
     * Spec 454 S-11 (spec 068's rule, ported from PageMetaTokens::handle): a call refused as "reconnect the page" marks the
     * page reconnect_needed only when a read-only probe with the same token is refused the same way. One probe per page
     * per PROBE_SECONDS (a lock; its answer stands that long); a probe with no answer marks nothing and holds no window.
     * A failure here is logged by its class and never replaces Meta's error the caller is handling.
     * @return string what was decided: marked, kept, skipped
     */
    public function rejected(string $page, #[\SensitiveParameter] string $token): string
    {
        try {
            if ($token === '' || !hash_equals($this->token($page), $token) || $this->needsReconnect($page)) return 'skipped';
            $key = 'meta-token-probe:' . hash('sha256', $token);
            $lock = Cache::lock($key . ':lock', self::PROBE_SECONDS);
            if (!$lock->get()) return 'skipped';
            $probe = $this->probe($token);
            if ($probe === 'no_answer') $lock->release();
            if ($probe !== 'refused') {
                Log::info('Meta token decision', ['page' => $page, 'probe' => $probe, 'outcome' => 'kept']);
                return 'kept';
            }
            $this->settings->set($page, self::PROVIDER, 'token_status', self::RECONNECT, false, null, true, self::SOURCE);
            Log::info('Meta token decision', ['page' => $page, 'probe' => $probe, 'outcome' => 'marked']);

            return 'marked';
        } catch (Throwable $e) {
            Log::warning('A refused Meta token could not be marked.', ['page' => $page, 'exception' => $e::class]);

            return 'skipped';
        }
    }

    /** ok, refused (a reconnect-the-page error again), error (another error: says nothing of the token) or no_answer. */
    private function probe(#[\SensitiveParameter] string $token): string
    {
        try {
            $answer = app(GraphClient::class)->tokenProbe(MetaApp::current(), $token);
        } catch (GraphException) {
            return 'no_answer';
        }
        if ($answer['status'] >= 200 && $answer['status'] < 300) return 'ok';
        $e = GraphException::make('tokenProbe', $answer['body'], $answer['status']);

        return SendFailure::reason($e->metaCode, $e->metaSubcode) === SendFailure::RECONNECT_PAGE ? 'refused' : 'error';
    }

    /** Records whether Meta took a comment call for the page (ok) or refused it for permission. Never blocks the answer. */
    public function commented(string $page, bool $allowed): void
    {
        try {
            $this->settings->set($page, self::PROVIDER, 'comments', $allowed ? 'ok' : 'no_permission', false, null, true, self::SOURCE);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
