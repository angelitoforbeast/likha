<?php

namespace App\Services\Meta;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * Spec 454: the only code in the site that talks to the Meta Graph API, ported from the bot's GraphClient (the send,
 * attachment, comment, page-connect and probe parts; the lanes, the Messenger profile and the CAPI calls are left out).
 * Every call sends the token as a Bearer header (never in the URL) with its appsecret_proof (the OAuth exchanges, which
 * have no token yet, send client_secret in a POST form body instead), and turns every failure into a fresh, unchained
 * GraphException that names the endpoint and Meta's error code only: never a token, the secret, a URL or Meta's text.
 *
 * Unlike the bot, a refused token fires no event here: the caller (MetaProvider, MetaComments) asks MetaPages to probe
 * before it marks the page (spec 068's rule, MetaPages::rejected).
 */
class GraphClient
{
    private const BASE_URL = 'https://graph.facebook.com/';

    public const PROFILE_TIMEOUT = 5;

    public const TIMEOUT = 10;

    private const OAUTH_PATH = 'oauth/access_token';

    /** Spec 454 S-02: every field the site's bot needs (the bot's own fields and the external ones, in one call). */
    public const SUBSCRIBED_FIELDS = 'messages,messaging_postbacks,messaging_optins,messaging_referrals,message_echoes,message_deliveries,message_reads,feed';

    private const MAX_NAME_LENGTH = 255;

    private const UPLOAD_TYPES = ['image', 'video', 'audio', 'file'];

    public static function appSecretProof(#[\SensitiveParameter] string $token, MetaApp $app): string
    {
        return hash_hmac('sha256', $token, $app->secret);
    }

    /**
     * A customer's full name and first name; each null when Meta withholds or garbles it.
     *
     * @return array{name: ?string, first_name: ?string}
     */
    public function userProfile(MetaApp $app, string $psid, #[\SensitiveParameter] string $pageToken): array
    {
        if (! MetaId::isValid($psid)) {
            throw $this->failure('userProfile');
        }

        $body = $this->request($app, 'userProfile', 'GET', $psid, $pageToken, ['fields' => 'first_name,last_name'], self::PROFILE_TIMEOUT);
        [$first, $last] = array_map(fn (string $k): string => is_string($body[$k] ?? null) && mb_check_encoding($body[$k], 'UTF-8') ? (string) preg_replace('/^[\s\x{00A0}\x{200B}]+|[\s\x{00A0}\x{200B}]+$/u', '', str_replace("\0", '', $body[$k])) : '', ['first_name', 'last_name']);
        $name = implode(' ', array_filter([$first, $last], fn (string $p) => $p !== ''));

        return [
            'name' => $name !== '' && mb_strlen($name) <= self::MAX_NAME_LENGTH ? $name : null,
            'first_name' => $first !== '' && mb_strlen($first) <= self::MAX_NAME_LENGTH ? $first : null,
        ];
    }

    /**
     * One message to a customer through the Send API: `$message` is the Graph `message` object (OutboundMessage builds
     * it). Returns Meta's answer: the message id (checked) and, for a reusable media send, the attachment id (digits or null).
     *
     * @param  array<string, mixed>  $message
     * @return array{message_id: string, attachment_id: ?string}
     */
    public function sendMessage(MetaApp $app, string $pageMetaId, #[\SensitiveParameter] string $pageToken, string $psid, array $message, int $timeout = self::TIMEOUT, string $messagingType = 'RESPONSE'): array
    {
        $endpoint = 'sendMessage';

        if (! MetaId::isValid($pageMetaId) || ! MetaId::isValid($psid)) {
            throw $this->failure($endpoint);
        }

        $body = $this->request($app, $endpoint, 'POST', $pageMetaId.'/messages', $pageToken, [
            'recipient' => ['id' => $psid],
            'messaging_type' => $messagingType,
            'message' => $message,
        ], $timeout);

        if (! MetaId::isMid($body['message_id'] ?? null)) {
            throw $this->failure($endpoint);
        }

        return ['message_id' => $body['message_id'], 'attachment_id' => MetaId::isValid($body['attachment_id'] ?? null) ? $body['attachment_id'] : null];
    }

    /**
     * A downloaded file uploaded to the page (Attachment Upload API, multipart). Returns the attachment id.
     */
    public function uploadAttachment(MetaApp $app, string $pageMetaId, #[\SensitiveParameter] string $pageToken, string $type, StreamInterface $file, string $fileName, string $contentType, int $timeout = self::TIMEOUT): string
    {
        $endpoint = 'uploadAttachment';

        if (! MetaId::isValid($pageMetaId) || ! in_array($type, self::UPLOAD_TYPES, true)) {
            throw $this->failure($endpoint);
        }

        $message = (string) json_encode(['attachment' => ['type' => $type, 'payload' => ['is_reusable' => true]]]);

        $id = $this->request($app, $endpoint, 'POST', $pageMetaId.'/message_attachments', $pageToken, ['message' => $message], $timeout,
            file: ['filedata', $file, $fileName, ['Content-Type' => $contentType]])['attachment_id'] ?? null;

        if (! MetaId::isValid($id)) {
            throw $this->failure($endpoint);
        }

        return $id;
    }

    /** A sender action through the Send API: `mark_seen` or `typing_on`. */
    public function senderAction(MetaApp $app, string $pageMetaId, #[\SensitiveParameter] string $pageToken, string $psid, string $action, int|float $timeout = self::TIMEOUT): void
    {
        if (! MetaId::isValid($pageMetaId) || ! MetaId::isValid($psid)) {
            throw $this->failure('senderAction');
        }

        $this->request($app, 'senderAction', 'POST', $pageMetaId.'/messages', $pageToken, [
            'recipient' => ['id' => $psid],
            'sender_action' => $action,
        ], $timeout);
    }

    /** A public reply as the page under a comment. Returns the new comment's id. */
    public function replyToComment(MetaApp $app, string $commentId, #[\SensitiveParameter] string $pageToken, string $message): string
    {
        $endpoint = 'replyToComment';

        if (! MetaId::isObjectId($commentId)) {
            throw $this->failure($endpoint);
        }

        $id = $this->request($app, $endpoint, 'POST', $commentId.'/comments', $pageToken, ['message' => $message], self::TIMEOUT)['id'] ?? null;

        if (! MetaId::isObjectId($id)) {
            throw $this->failure($endpoint);
        }

        return $id;
    }

    /**
     * A private reply to a comment's author in Messenger: the Send API with the comment as the recipient.
     *
     * @return array{message_id: string, recipient_id: ?string}
     */
    public function privateReply(MetaApp $app, string $pageMetaId, #[\SensitiveParameter] string $pageToken, string $commentId, string $text): array
    {
        $endpoint = 'privateReply';

        if (! MetaId::isValid($pageMetaId) || ! MetaId::isObjectId($commentId)) {
            throw $this->failure($endpoint);
        }

        $body = $this->request($app, $endpoint, 'POST', $pageMetaId.'/messages', $pageToken, [
            'recipient' => ['comment_id' => $commentId],
            'message' => ['text' => $text],
        ], self::TIMEOUT);

        if (! MetaId::isMid($body['message_id'] ?? null)) {
            throw $this->failure($endpoint);
        }

        return ['message_id' => $body['message_id'], 'recipient_id' => MetaId::normalize($body['recipient_id'] ?? null)];
    }

    /** The OAuth code from the login dialog for a short-lived user token (redirect_uri exactly as the dialog's). */
    public function exchangeCode(MetaApp $app, #[\SensitiveParameter] string $code, string $redirectUri): string
    {
        return $this->accessToken($app, 'exchangeCode', ['redirect_uri' => $redirectUri, 'code' => $code]);
    }

    /** A short-lived user token for a long-lived one. */
    public function longLivedUserToken(MetaApp $app, #[\SensitiveParameter] string $shortToken): string
    {
        return $this->accessToken($app, 'longLivedUserToken', ['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $shortToken]);
    }

    /**
     * The pages the user manages (first 100), each with its page token. Entries without a valid id, a name of 1-255
     * characters and a token are left out. `manage`: the person has full control (the MANAGE task), which connecting needs.
     *
     * @return list<array{id: string, name: string, access_token: string, manage: bool}>
     */
    public function pagesForUser(MetaApp $app, #[\SensitiveParameter] string $userToken): array
    {
        $endpoint = 'pagesForUser';
        $data = $this->request($app, $endpoint, 'GET', 'me/accounts', $userToken, ['fields' => 'id,name,access_token,tasks', 'limit' => 100], self::TIMEOUT)['data'] ?? null;

        if (! is_array($data) || ! array_is_list($data)) {
            throw $this->failure($endpoint);
        }

        $pages = [];
        foreach ($data as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = is_string($entry['name'] ?? null) ? str_replace("\0", '', $entry['name']) : null;
            $token = $entry['access_token'] ?? null;
            $tasks = is_array($entry['tasks'] ?? null) && array_is_list($entry['tasks']) ? array_filter($entry['tasks'], 'is_string') : [];

            if (MetaId::isValid($entry['id'] ?? null) && is_string($name) && trim($name) !== '' && mb_strlen($name) <= self::MAX_NAME_LENGTH
                && is_string($token) && $token !== '' && array_intersect($tasks, ['MANAGE', 'MODERATE', 'MESSAGING']) !== []) {
                $pages[] = ['id' => $entry['id'], 'name' => trim($name), 'access_token' => $token, 'manage' => in_array('MANAGE', $tasks, true)];
            }
        }

        return $pages;
    }

    /**
     * The person who signed in with Facebook Login: their app-scoped id and name.
     *
     * @return array{id: string, name: string}
     */
    public function me(MetaApp $app, #[\SensitiveParameter] string $userToken): array
    {
        $endpoint = 'me';
        $body = $this->request($app, $endpoint, 'GET', 'me', $userToken, ['fields' => 'id,name'], self::PROFILE_TIMEOUT);
        $name = is_string($body['name'] ?? null) ? trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $body['name'])) : '';

        if (! MetaId::isValid($body['id'] ?? null) || $name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw $this->failure($endpoint);
        }

        return ['id' => $body['id'], 'name' => $name];
    }

    /** Subscribes the app to the page's webhooks with every field the site needs (SUBSCRIBED_FIELDS). */
    public function subscribeApp(MetaApp $app, string $pageId, #[\SensitiveParameter] string $pageToken): void
    {
        $this->subscription($app, 'subscribeApp', 'POST', $pageId, $pageToken, ['subscribed_fields' => self::SUBSCRIBED_FIELDS]);
    }

    /** Stops the page's webhooks to the app. */
    public function unsubscribeApp(MetaApp $app, string $pageId, #[\SensitiveParameter] string $pageToken): void
    {
        $this->subscription($app, 'unsubscribeApp', 'DELETE', $pageId, $pageToken, []);
    }

    /**
     * Spec 068 (ported): whether Meta still takes a page token after a call refused it as needing a reconnect. A read-only
     * GET of /me?fields=id: nothing is sent, so it can not reach a customer. The answer comes back whatever its status.
     *
     * @return array{status: int, body: array<mixed>}
     */
    public function tokenProbe(MetaApp $app, #[\SensitiveParameter] string $pageToken): array
    {
        [$client, $url, $params] = $this->prepare($app, 'tokenProbe', 'GET', 'me', $pageToken, ['fields' => 'id'], self::PROFILE_TIMEOUT);

        try {
            $response = $client->get($url, $params);
        } catch (ConnectionException $e) {
            throw GraphException::network('tokenProbe', self::networkKind($e));
        } catch (Throwable) {
            throw GraphException::network('tokenProbe', 'other');
        }

        return ['status' => $response->status(), 'body' => $this->decode($response) ?? []];
    }

    /**
     * @param  'POST'|'DELETE'  $method
     * @param  array<string, string>  $params
     */
    private function subscription(MetaApp $app, string $endpoint, string $method, string $pageId, #[\SensitiveParameter] string $pageToken, array $params): void
    {
        if (! MetaId::isValid($pageId)) {
            throw $this->failure($endpoint);
        }

        $success = $this->request($app, $endpoint, $method, $pageId.'/subscribed_apps', $pageToken, $params, self::TIMEOUT)['success'] ?? null;

        if ($success !== true && $success !== 'true') {
            throw $this->failure($endpoint);
        }
    }

    /** @param  array<string, string>  $params */
    private function accessToken(MetaApp $app, string $endpoint, #[\SensitiveParameter] array $params): string
    {
        $token = $this->request($app, $endpoint, 'POST', self::OAUTH_PATH, null, $params, self::TIMEOUT)['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw $this->failure($endpoint);
        }

        return $token;
    }

    /**
     * A call to the Graph API with the token as a Bearer header and its appsecret_proof: in the query string for GET and
     * DELETE (the proof is not a secret), in the JSON body for POST. Returns the decoded JSON object. The OAuth exchange
     * (token null, POST to oauth/access_token only) carries client_id and client_secret in a form body instead.
     *
     * @param  'GET'|'POST'|'DELETE'  $method
     * @param  array<string, mixed>  $params
     * @param  array{string, StreamInterface, string, array<string, string>}|null  $file
     * @return array<mixed>
     */
    private function request(MetaApp $app, string $endpoint, string $method, string $path, #[\SensitiveParameter] ?string $token, #[\SensitiveParameter] array $params, int|float $timeout, ?array $file = null): array
    {
        [$client, $url, $params] = $this->prepare($app, $endpoint, $method, $path, $token, $params, $timeout);

        if ($file !== null) {
            $client = $client->attach(...$file);
        }

        try {
            $response = match ($method) {
                'GET' => $client->get($url, $params),
                'DELETE' => $client->withQueryParameters($params)->delete($url),
                default => $client->post($url, $params),
            };
        } catch (ConnectionException $e) {
            throw GraphException::network($endpoint, self::networkKind($e));
        } catch (Throwable) {
            throw GraphException::network($endpoint, 'other');
        }

        $body = $this->decode($response);

        if (! $response->successful() || $body === null) {
            throw GraphException::make($endpoint, $body, $response->status());
        }

        return $body;
    }

    /**
     * @param  'GET'|'POST'|'DELETE'  $method
     * @param  array<string, mixed>  $params
     * @return array{PendingRequest, string, array<string, mixed>}
     */
    private function prepare(MetaApp $app, string $endpoint, string $method, string $path, #[\SensitiveParameter] ?string $token, #[\SensitiveParameter] array $params, int|float $timeout): array
    {
        $isExchange = $token === null;

        if (! $app->configured() || $token === '' || ($isExchange && ($path !== self::OAUTH_PATH || $method !== 'POST'))) {
            throw $this->failure($endpoint);
        }

        $url = self::BASE_URL.$app->graphVersion.'/'.$path;

        if ($isExchange) {
            $params = ['client_id' => $app->appId, 'client_secret' => $app->secret, ...$params];
        } else {
            $params['appsecret_proof'] = self::appSecretProof($token, $app);
        }

        $client = Http::acceptJson()->connectTimeout(min(5, $timeout))->timeout($timeout);

        return [$isExchange ? $client->asForm() : $client->withToken($token), $url, $params];
    }

    /** cURL 6 (DNS) and 7 (could not connect) mean nothing reached Meta; anything else (28 timeout, a reset) may have. */
    public static function networkKind(ConnectionException $e): string
    {
        if (preg_match('/cURL error (\d+)/', $e->getMessage(), $m) === 1) {
            return match ((int) $m[1]) {
                6, 7 => 'connect',
                28 => 'timeout',
                default => 'other',
            };
        }

        return 'other';
    }

    /** @return array<mixed>|null */
    private function decode(Response $response): ?array
    {
        $body = json_decode($response->body(), true);

        return is_array($body) ? $body : null;
    }

    private function failure(string $endpoint): GraphException
    {
        return GraphException::make($endpoint);
    }
}
