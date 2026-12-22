<?php

namespace App\Services\Meta;

use App\Jobs\HandleGatewayEvent;
use App\Models\BotcakeChat;
use App\Services\Chatbot\ChatbotProvider;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Spec 454 S-04/S-05: one signed Meta delivery entry (ProcessMetaWebhook) as the site's flat gateway events
 * (EventNormalizer::flat), each run through HandleGatewayEvent in Meta's order, exactly like a gateway event, so flows,
 * bookings, comments and the delivery/read/echo life all work unchanged. Only a meta page's events go on: an event for
 * a page the map does not know, or for a page that is not a meta page (ChatbotProvider::name), is ignored and counted
 * (meta-events:<date>:unknown_page / not_meta_page). Nothing runs while the server has no Meta app.
 *
 * A delivery Meta sends again (same mid, comment id or item) is handled once: an event key seen in the last day is a
 * duplicate here, and HandleGatewayEvent, ChatEchoes and CommentReplies each still check their own rows (the chat's
 * message_id, the echo's mid, the unique comment_id), so a copy after a cache flush, or two at once, is stored once.
 *
 * A message or postback of a customer the site has no name for gets the name from Meta's profile (one read per customer
 * per day, 5 s, any failure is no name).
 */
class MetaInbound
{
    public const VIA = 'meta';
    private const SEEN_SECONDS = 86400;
    private const PROFILE_SECONDS = 86400;

    public function __construct(private MetaPages $pages)
    {
    }

    /** @param array<mixed> $payload */
    public function handle(array $payload): void
    {
        if (!MetaApp::on()) {
            self::count('off');
            return;
        }
        foreach (EventNormalizer::flat($payload) as $e) $this->one($e);
    }

    /** @param array<string, mixed> $e a flat event (EventNormalizer::flat) */
    private function one(array $e): void
    {
        $page = BotcakeChat::pageMap()[(string) $e['page_id']] ?? null;
        if ($page === null) {
            self::count('unknown_page');
            return;
        }
        if (ChatbotProvider::name($page) !== ChatbotProvider::META) {
            self::count('not_meta_page');
            return;
        }
        $seen = 'meta-events:seen:' . sha1((string) $e['event_key']);
        if (!Cache::add($seen, 1, self::SEEN_SECONDS)) {
            self::count('duplicate');
            return;
        }
        try {
            if (in_array($e['type'], ['message', 'postback'], true) && !$e['is_echo']) $e['name'] = $this->name($page, (string) $e['page_id'], (string) $e['psid']);
            app()->call([new HandleGatewayEvent(HandleGatewayEvent::fields($e, self::VIA)), 'handle']);
        } catch (Throwable $ex) {
            Cache::forget($seen); // not handled: Meta's next copy (or the job's retry) is taken
            throw $ex;
        }
    }

    /** The customer's name from Meta's profile, once per customer per day; null when Meta gives none or does not answer. */
    private function name(string $page, string $pageId, string $psid): ?string
    {
        if (!MetaId::isValid($psid)) return null;
        $key = 'meta-profile:' . $pageId . ':' . $psid;
        $known = Cache::get($key);
        if (is_array($known)) return $known['name'];
        $token = $this->pages->token($page);
        if ($token === '') return null;
        try {
            $name = app(GraphClient::class)->userProfile(MetaApp::current(), $psid, $token)['name'];
        } catch (Throwable) {
            $name = null; // an unreadable profile is no name, never a stopped event
        }
        Cache::put($key, ['name' => $name], self::PROFILE_SECONDS);

        return $name;
    }

    /** Count per day (Manila), 3 days. */
    public static function count(string $what): void
    {
        try {
            $key = 'meta-events:' . now('Asia/Manila')->toDateString() . ':' . $what;
            Cache::add($key, 0, now()->addDays(3));
            Cache::increment($key);
        } catch (Throwable) {
        }
    }

    public static function counted(string $what): int
    {
        return (int) Cache::get('meta-events:' . now('Asia/Manila')->toDateString() . ':' . $what, 0);
    }
}
