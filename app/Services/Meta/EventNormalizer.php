<?php

namespace App\Services\Meta;

/**
 * Spec 454 S-04: one Meta webhook delivery (object "page") as the flat events the site already takes from the gateway
 * (HandleGatewayEvent::fields), ported from the bot's EventNormalizer (spec 007/014, the same JSON the bot forwards):
 * one per `entry[].messaging[]` and `entry[].standby[]` item and one per new comment in `entry[].changes[]` (field
 * feed). Items of a kind that is not handled (reactions, policy notices) and items without valid ids are left out.
 *
 * The flat event is the bot's forwarded body: `kind: event`, an `event_id`, then the normalised payload. Two site
 * additions: a delivery's or read's `watermark` and a delivery's `mids` are also top-level (where fields() reads them),
 * and an `optin` item is an event of type optin (counted by HandleGatewayEvent, never answered).
 *
 * Every event has a dedupe key (`event_key`): `<page>:m:<mid>` for a message or echo, `<page>:s:<mid>` for a standby
 * message, `<page>:c:<comment_id>` for a comment, `<page>:h:<sha256 of the raw item>` for the rest (Meta retries a
 * delivery with the same body, so the same item hashes the same). The event_id is made from it (40 characters), so an
 * event without a mid (a referral, an old postback) keeps one id on every retry.
 */
final class EventNormalizer
{
    public const MAX_PAYLOAD_LENGTH = 1000;

    /**
     * @param  array<mixed>  $payload  the decoded webhook body
     * @return list<array<string, mixed>>
     */
    public static function flat(array $payload): array
    {
        return array_map(function (array $e) {
            $p = $e['payload'];
            $flat = ['kind' => 'event', 'event_id' => substr(hash('sha256', $e['event_key']), 0, 40), 'event_key' => $e['event_key']] + $p;
            if (is_array($p['delivery'] ?? null)) $flat += ['watermark' => $p['delivery']['watermark'], 'mids' => $p['delivery']['mids']];
            if (is_array($p['read'] ?? null)) $flat += ['watermark' => $p['read']['watermark']];

            return $flat;
        }, self::normalize($payload));
    }

    /**
     * @param  array<mixed>  $payload
     * @return list<array{event_key: string, meta_page_id: string, type: string, psid: ?string, mid: ?string, payload: array<string, mixed>}>
     */
    public static function normalize(array $payload): array
    {
        if (($payload['object'] ?? null) !== 'page' || ! is_array($payload['entry'] ?? null)) {
            return [];
        }

        $events = [];

        foreach ($payload['entry'] as $entry) {
            if (! is_array($entry) || ($pageId = MetaId::normalize($entry['id'] ?? null)) === null) {
                continue;
            }

            foreach (['messaging' => false, 'standby' => true] as $list => $standby) {
                foreach (is_array($entry[$list] ?? null) ? $entry[$list] : [] as $item) {
                    if (is_array($item) && ($event = self::item($pageId, $item, $standby)) !== null) {
                        $events[] = $event;
                    }
                }
            }

            foreach (is_array($entry['changes'] ?? null) ? $entry['changes'] : [] as $change) {
                if (is_array($change) && ($event = self::comment($pageId, $change)) !== null) {
                    $events[] = $event;
                }
            }
        }

        return $events;
    }

    /**
     * A new comment on the page's feed: field feed, item comment, verb add. `from` may be empty (Standard access), so its
     * id and name may be null.
     *
     * @param  array<mixed>  $change
     */
    private static function comment(string $pageId, array $change): ?array
    {
        $value = is_array($change['value'] ?? null) ? $change['value'] : [];

        if (($change['field'] ?? null) !== 'feed' || ($value['item'] ?? null) !== 'comment' || ($value['verb'] ?? null) !== 'add'
            || ! MetaId::isObjectId($commentId = $value['comment_id'] ?? null) || ! MetaId::isObjectId($postId = $value['post_id'] ?? null)) {
            return null;
        }

        $parentId = MetaId::isObjectId($value['parent_id'] ?? null) ? $value['parent_id'] : null;
        $from = is_array($value['from'] ?? null) ? $value['from'] : [];
        $fromId = MetaId::normalize($from['id'] ?? null);
        $created = is_int($value['created_time'] ?? null) && $value['created_time'] > 0 ? $value['created_time'] : null;

        return [
            'event_key' => $pageId.':c:'.$commentId,
            'meta_page_id' => $pageId,
            'type' => 'comment',
            'psid' => null,
            'mid' => null,
            'payload' => [
                'page_id' => $pageId,
                'type' => 'comment',
                'comment_id' => $commentId,
                'post_id' => $postId,
                'parent_id' => $parentId,
                'message' => is_string($value['message'] ?? null) ? $value['message'] : null,
                'created_time' => $created,
                'from_id' => $fromId,
                'from_name' => is_string($from['name'] ?? null) && $from['name'] !== '' ? $from['name'] : null,
                'is_reply' => $parentId !== null && $parentId !== $postId,
                'is_page_author' => $fromId === $pageId,
            ],
        ];
    }

    /** @param  array<mixed>  $item */
    private static function item(string $pageId, array $item, bool $standby): ?array
    {
        $kind = self::kind($item);

        if ($kind === null) {
            return null;
        }

        $message = is_array($item['message'] ?? null) ? $item['message'] : [];
        $isEcho = $kind === 'echo';

        // In an echo the page is the sender and the customer the recipient.
        $psid = MetaId::normalize($isEcho ? ($item['recipient']['id'] ?? null) : ($item['sender']['id'] ?? null));

        if ($psid === null) {
            return null;
        }

        $mid = MetaId::isMid($message['mid'] ?? null) ? $message['mid'] : null;
        $postback = is_array($item['postback'] ?? null) ? $item['postback'] : null;

        if ($mid === null && $postback !== null && MetaId::isMid($postback['mid'] ?? null)) {
            $mid = $postback['mid'];
        }

        $text = is_string($message['text'] ?? null) ? $message['text'] : null;
        $timestamp = is_int($item['timestamp'] ?? null) ? $item['timestamp'] : null;
        $type = $standby ? 'standby' : $kind;

        $normalised = [
            'page_id' => $pageId,
            'psid' => $psid,
            'type' => $type,
            'standby' => $standby,
            'standby_of' => $standby ? $kind : null,
            'mid' => $mid,
            'timestamp' => $timestamp,
            'text' => $text,
            'attachments' => self::attachments($message['attachments'] ?? null),
            'quick_reply_payload' => self::tapPayload($message['quick_reply']['payload'] ?? null),
            'reply_to_mid' => MetaId::isMid($message['reply_to']['mid'] ?? null) ? $message['reply_to']['mid'] : null,
            'postback' => $postback === null ? null : [
                'title' => is_string($postback['title'] ?? null) ? $postback['title'] : null,
                'payload' => self::tapPayload($postback['payload'] ?? null),
            ],
            'referral' => self::referral($item['referral'] ?? $message['referral'] ?? $postback['referral'] ?? null),
            'is_echo' => $isEcho,
            'app_id' => $isEcho ? MetaId::normalize($message['app_id'] ?? null) : null,
            'echo_metadata' => $isEcho && is_string($message['metadata'] ?? null) ? $message['metadata'] : null,
            'delivery' => $kind === 'delivery' ? [
                'mids' => array_values(array_filter(is_array($item['delivery']['mids'] ?? null) ? $item['delivery']['mids'] : [], [MetaId::class, 'isMid'])),
                'watermark' => is_int($item['delivery']['watermark'] ?? null) ? $item['delivery']['watermark'] : null,
            ] : null,
            'read' => $kind === 'read' ? [
                'watermark' => is_int($item['read']['watermark'] ?? null) ? $item['read']['watermark'] : null,
            ] : null,
        ];

        $key = $mid !== null && in_array($kind, ['message', 'echo'], true)
            ? $pageId.($standby ? ':s:' : ':m:').$mid
            : $pageId.':h:'.hash('sha256', ($standby ? 's' : 'm').json_encode($item));

        return [
            'event_key' => $key,
            'meta_page_id' => $pageId,
            'type' => $type,
            'psid' => $psid,
            'mid' => $mid,
            'payload' => $normalised,
        ];
    }

    /** The payload of a button or quick reply tap, within Meta's limit; anything else is null. */
    private static function tapPayload(mixed $payload): ?string
    {
        return is_string($payload) && mb_strlen($payload) <= self::MAX_PAYLOAD_LENGTH ? $payload : null;
    }

    /** @param  array<mixed>  $item */
    private static function kind(array $item): ?string
    {
        return match (true) {
            is_array($item['message'] ?? null) => ($item['message']['is_echo'] ?? false) === true ? 'echo' : 'message',
            is_array($item['postback'] ?? null) => 'postback',
            is_array($item['referral'] ?? null) => 'referral',
            is_array($item['delivery'] ?? null) => 'delivery',
            is_array($item['read'] ?? null) => 'read',
            is_array($item['optin'] ?? null) => 'optin',
            default => null,
        };
    }

    /** @return list<array{type: string, url: ?string, title: ?string, sticker_id: ?string}> */
    private static function attachments(mixed $attachments): array
    {
        if (! is_array($attachments)) {
            return [];
        }

        $out = [];

        foreach ($attachments as $attachment) {
            if (! is_array($attachment) || ! is_string($attachment['type'] ?? null)) {
                continue;
            }

            $payload = is_array($attachment['payload'] ?? null) ? $attachment['payload'] : [];
            $title = $attachment['title'] ?? $payload['title'] ?? null;

            $out[] = [
                'type' => $attachment['type'],
                'url' => is_string($payload['url'] ?? null) ? $payload['url'] : null,
                'title' => is_string($title) ? $title : null,
                'sticker_id' => MetaId::normalize($payload['sticker_id'] ?? null),
            ];
        }

        return $out;
    }

    /** The ad referral: {ad_id, ref, source, type}, or null. */
    private static function referral(mixed $referral): ?array
    {
        if (! is_array($referral)) {
            return null;
        }

        $string = fn (string $key): ?string => is_string($referral[$key] ?? null) || is_int($referral[$key] ?? null) ? (string) $referral[$key] : null;

        return ['ad_id' => $string('ad_id'), 'ref' => $string('ref'), 'source' => $string('source'), 'type' => $string('type')];
    }
}
