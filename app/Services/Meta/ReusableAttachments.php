<?php

namespace App\Services\Meta;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Spec 454 S-06, ported from the bot (specs 064 and 105): a picture, video or file goes to Meta by link only the first
 * time, marked is_reusable, and the attachment id Meta answers with is remembered (cache, 30 days, no table) for the
 * server's Meta app, the page and the exact link; the next send of that link to that page goes by the id. When Meta
 * refuses the id, it is forgotten and the message goes once more by link. When Meta could not fetch the link (subcode
 * 2018047), it is tried once more by link after a pause, then the site downloads the file itself (MediaDownload's
 * rules) and uploads it to the page, and sends by the new id. Anything else is thrown for the caller.
 * No token, link or customer id is ever part of a log line; the key holds the link hashed.
 */
final class ReusableAttachments
{
    public const TTL_SECONDS = 30 * 86_400;

    public const RETRY_PAUSE_MS = 2000;

    public const UPLOAD_FAILED_SUBCODE = 2018047;

    private const REFUSED_ID_SUBCODE = 2018074;

    private const MEDIA_TYPES = ['image', 'video', 'file', 'audio'];

    /**
     * Sends one message as GraphClient::sendMessage does and returns Meta's message id.
     *
     * @param  array<string, mixed>  $message  the Graph message object
     *
     * @throws GraphException
     */
    public static function send(GraphClient $graph, MetaApp $app, string $pageMetaId, #[\SensitiveParameter] string $token, string $psid, array $message, int $timeout, string $messagingType): string
    {
        $url = self::link($message);

        if ($url === null) {
            return $graph->sendMessage($app, $pageMetaId, $token, $psid, $message, $timeout, $messagingType)['message_id'];
        }

        $key = self::key($app, $pageMetaId, $url);
        $id = self::read($key);

        if ($id !== null) {
            try {
                return $graph->sendMessage($app, $pageMetaId, $token, $psid, self::withPayload($message, ['attachment_id' => $id]), $timeout, $messagingType)['message_id'];
            } catch (GraphException $e) {
                if (! self::refusesId($e)) {
                    throw $e;
                }
                self::forget($key);
            }
        }

        try {
            $answer = self::byLink($graph, $app, $pageMetaId, $token, $psid, $message, $url, $timeout, $messagingType);
        } catch (GraphException $e) {
            if ($e->metaSubcode !== self::UPLOAD_FAILED_SUBCODE) {
                throw $e;
            }
            $answer = self::fallback($graph, $app, $pageMetaId, $token, $psid, $message, $url, $key, $timeout, $messagingType, $e);
        }

        if ($answer['attachment_id'] !== null) {
            self::write($key, $answer['attachment_id']);
        }

        return $answer['message_id'];
    }

    /** The id remembered for a link to a page, or null. */
    public static function remembered(MetaApp $app, string $pageMetaId, string $url): ?string
    {
        return self::read(self::key($app, $pageMetaId, $url));
    }

    /** @return array{message_id: string, attachment_id: ?string} */
    private static function byLink(GraphClient $graph, MetaApp $app, string $pageMetaId, string $token, string $psid, array $message, string $url, int $timeout, string $messagingType): array
    {
        return $graph->sendMessage($app, $pageMetaId, $token, $psid, self::withPayload($message, ['url' => $url, 'is_reusable' => true]), $timeout, $messagingType);
    }

    /** @return array{message_id: string, attachment_id: ?string} */
    private static function fallback(GraphClient $graph, MetaApp $app, string $pageMetaId, string $token, string $psid, array $message, string $url, string $key, int $timeout, string $messagingType, GraphException $original): array
    {
        $type = $message['attachment']['type'];
        $step = 'retry';

        try {
            Sleep::for(self::RETRY_PAUSE_MS)->milliseconds();
            try {
                $answer = self::byLink($graph, $app, $pageMetaId, $token, $psid, $message, $url, $timeout, $messagingType);
                $step = 'retry_ok';

                return $answer;
            } catch (GraphException $e) {
                if ($e->metaSubcode !== self::UPLOAD_FAILED_SUBCODE) {
                    throw $e;
                }
            }

            $step = 'download';
            try {
                $file = app(MediaDownload::class)->fetch($url, $type === 'audio' ? 'file' : $type, MediaDownload::TIMEOUT_SECONDS);
            } catch (Throwable) {
                throw $original;
            }

            $step = 'upload';
            try {
                $id = $graph->uploadAttachment($app, $pageMetaId, $token, $type, $file->body, $file->fileName, $file->contentType, $timeout);
            } catch (GraphException) {
                throw $original;
            } finally {
                $file->body->close();
            }
            self::write($key, $id);

            $step = 'send_by_id';
            $answer = $graph->sendMessage($app, $pageMetaId, $token, $psid, self::withPayload($message, ['attachment_id' => $id]), $timeout, $messagingType);
            $step = 'upload_ok';

            return $answer;
        } finally {
            $host = parse_url($url, PHP_URL_HOST);
            Log::info('Meta: a media link Meta could not fetch.', ['page_id' => $pageMetaId, 'type' => $type, 'host' => is_string($host) ? strtolower($host) : null, 'step' => $step]);
        }
    }

    private static function link(array $message): ?string
    {
        $a = $message['attachment'] ?? null;
        if (! is_array($a) || ! in_array($a['type'] ?? null, self::MEDIA_TYPES, true) || ! is_array($a['payload'] ?? null)) {
            return null;
        }
        $url = $a['payload']['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    private static function withPayload(array $message, array $payload): array
    {
        $message['attachment']['payload'] = $payload;

        return $message;
    }

    private static function refusesId(GraphException $e): bool
    {
        if ($e->metaCode !== 100 || SendFailure::reason($e->metaCode, $e->metaSubcode) !== SendFailure::UNKNOWN) {
            return false;
        }

        return $e->metaSubcode === self::REFUSED_ID_SUBCODE || ($e->namesAttachment && $e->metaSubcode !== self::UPLOAD_FAILED_SUBCODE);
    }

    private static function key(MetaApp $app, string $pageMetaId, string $url): string
    {
        return 'meta:attachment:'.$app->appId.':'.$pageMetaId.':'.hash('sha256', $url);
    }

    private static function read(string $key): ?string
    {
        try {
            $id = Cache::get($key);
        } catch (Throwable) {
            return null;
        }

        return MetaId::isValid($id) ? $id : null;
    }

    private static function write(string $key, string $id): void
    {
        try {
            Cache::put($key, $id, self::TTL_SECONDS);
        } catch (Throwable) {
        }
    }

    private static function forget(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (Throwable) {
        }
    }
}
