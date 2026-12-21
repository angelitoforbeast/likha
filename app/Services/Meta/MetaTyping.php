<?php

namespace App\Services\Meta;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Spec 454: "typing…" while the bot thinks, on a meta page (GatewayTyping::start hands it here): one sender_action
 * typing_on to Meta, once per customer per 15 s, a short timeout, at most half the page's send window (so it never
 * takes the slots of the messages), and any failure is ignored: it never stops or fails the run.
 * services.meta_app.typing = false (META_TYPING): off. Counted per day (Manila): calls and failed.
 */
class MetaTyping
{
    private const ONCE_SECONDS = 15;
    private const TIMEOUT = 1.5;

    public static function start(string $pageName, string $pageId, string $psid): void
    {
        try {
            if (! config('services.meta_app.typing')) return;
            $app = MetaApp::current();
            $pages = app(MetaPages::class);
            $token = $pages->token($pageName);
            if (! $app->configured() || $token === '' || $pages->needsReconnect($pageName)) return;
            $metaPageId = $pages->pageId($pageName) ?: $pageId;
            if (! Cache::add('meta-typing:'.$metaPageId.':'.$psid, 1, self::ONCE_SECONDS)) return;
            if (app(PageSendLimiter::class)->acquire($metaPageId, PageSendLimiter::spare()) !== 0) return;
        } catch (Throwable $e) {
            report($e);

            return;
        }

        self::count('calls');
        try {
            app(GraphClient::class)->senderAction($app, $metaPageId, $token, $psid, 'typing_on', self::TIMEOUT);
        } catch (Throwable) {
            self::count('failed'); // a typing that did not go is never an error of the run
        }
    }

    private static function count(string $what): void
    {
        try {
            $key = 'meta-typing:'.now('Asia/Manila')->toDateString().':'.$what;
            Cache::add($key, 0, now()->addDays(3));
            Cache::increment($key);
        } catch (Throwable) {
        }
    }
}
