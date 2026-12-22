<?php

namespace App\Services\Meta;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Spec 105: the bot's own download of a media link Meta could not fetch, so the file can be
 * uploaded to Meta. The link is untrusted (a flow, a broadcast or the gateway gives it), so:
 *
 * - https only, on the default port, without user info;
 * - the address cURL actually connected to must be public (no private, loopback, link-local,
 *   metadata, multicast or reserved address, IPv4-mapped forms included): checked in
 *   CURLOPT_PREREQFUNCTION, after the connection and before a byte is sent, so a second DNS
 *   answer (rebinding) can not slip past it, and the name lookup counts against the deadline;
 *   an address written in the link is refused before connecting;
 * - redirects are followed by hand, at most MAX_REDIRECTS, each hop checked the same way;
 * - the body stops at MAX_BYTES (Meta's attachment limit): a larger length is refused before
 *   reading, and the transfer is cut the moment more arrives;
 * - one deadline (TIMEOUT_SECONDS, or less if the caller has less) covers connecting and reading,
 *   across every hop;
 * - the content type must suit the attachment: image/* for an image, video/* for a video, any for
 *   a file.
 *
 * The bytes live in a php://temp stream (memory, then a temp file PHP deletes on close); the caller
 * closes it. No cookie, token or header of the bot's is sent.
 */
class MediaDownload
{
    /** Meta's attachment limit. */
    public const MAX_BYTES = 25 * 1024 * 1024;

    /** Connecting and reading together, all hops. */
    public const TIMEOUT_SECONDS = 15;

    public const MAX_REDIRECTS = 3;

    private const REDIRECTS = [301, 302, 303, 307, 308];

    private const MAX_FILE_NAME = 100;

    /** @var (callable(RequestInterface, array<string, mixed>): PromiseInterface)|null */
    private $handler;

    /**
     * @param  (callable(RequestInterface, array<string, mixed>): PromiseInterface)|null  $handler  a Guzzle handler; cURL by default (tests give their own)
     */
    public function __construct(?callable $handler = null, private int $maxBytes = self::MAX_BYTES)
    {
        $this->handler = $handler;
    }

    /**
     * Downloads the link for an attachment of $type within $seconds (never more than
     * TIMEOUT_SECONDS).
     *
     * @throws MediaDownloadFailed with the reason and what was seen so far
     */
    public function fetch(string $url, string $type, float $seconds): DownloadedMedia
    {
        $started = microtime(true);
        $deadline = $started + min((float) self::TIMEOUT_SECONDS, $seconds);
        $evidence = ['status' => null, 'ttfb_ms' => null, 'ms' => null, 'bytes' => null, 'content_type' => null];
        $client = new Client(['handler' => HandlerStack::create($this->handler ?? new CurlHandler)]);
        $sink = null;
        $refusedAddress = false;

        try {
            if (! defined('CURLOPT_PREREQFUNCTION')) {
                throw new MediaDownloadFailed('unsupported'); // no way to check the address: fail closed
            }

            for ($hop = 0; ; $hop++) {
                $this->check($url);
                $left = $deadline - microtime(true);

                if ($left <= 0) {
                    throw new MediaDownloadFailed('timeout');
                }

                $sink?->close();
                $sink = $this->sink();
                $headersAt = null;

                try {
                    $response = $client->request('GET', $url, [
                        'allow_redirects' => false,
                        'http_errors' => false,
                        'cookies' => false,
                        'timeout' => $left,
                        'connect_timeout' => $left,
                        'curl' => [CURLOPT_PREREQFUNCTION => static function (mixed $handle, string $address) use (&$refusedAddress): int {
                            if (self::isPublic($address)) {
                                return CURL_PREREQFUNC_OK;
                            }

                            $refusedAddress = true;

                            return CURL_PREREQFUNC_ABORT;
                        }],
                        'headers' => ['User-Agent' => 'MediaFetch/1.0', 'Accept' => '*/*'],
                        'sink' => $sink,
                        'on_headers' => function (ResponseInterface $response) use (&$headersAt, &$evidence, $type) {
                            $headersAt = microtime(true);
                            $this->checkHeaders($response, $type, $evidence);
                        },
                    ]);
                } catch (Throwable $e) {
                    throw $this->transferFailure($e, $sink, $refusedAddress);
                } finally {
                    $evidence['ttfb_ms'] = $headersAt === null ? $evidence['ttfb_ms'] : (int) round(($headersAt - $started) * 1000);
                }

                if (in_array($response->getStatusCode(), self::REDIRECTS, true) && $response->hasHeader('Location')) {
                    if ($hop >= self::MAX_REDIRECTS) {
                        throw new MediaDownloadFailed('redirects');
                    }

                    $url = $this->next($url, $response->getHeaderLine('Location'));

                    continue;
                }

                if ($sink->overflowed()) {
                    throw new MediaDownloadFailed('too_big');
                }

                if ($response->getStatusCode() !== 200) {
                    throw new MediaDownloadFailed('status');
                }

                $evidence['bytes'] = $sink->written();

                if ($sink->written() === 0) {
                    throw new MediaDownloadFailed('empty');
                }

                $sink->rewind();
                $evidence['ms'] = (int) round((microtime(true) - $started) * 1000);

                return new DownloadedMedia($sink, (string) $evidence['content_type'], self::fileName($url, $type), $evidence);
            }
        } catch (MediaDownloadFailed $e) {
            $sink?->close();
            $evidence['bytes'] ??= $sink?->written();
            $evidence['ms'] = (int) round((microtime(true) - $started) * 1000);

            throw $e->with($evidence);
        }
    }

    /**
     * Whether an address may be fetched: public unicast only. IPv4-mapped, -compatible and NAT64
     * IPv6 addresses are judged by the IPv4 address inside them.
     */
    public static function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16) {
            $prefix = substr($packed, 0, 12);

            if ($prefix === str_repeat("\0", 10)."\xff\xff" || $prefix === str_repeat("\0", 12) || $prefix === "\x00\x64\xff\x9b".str_repeat("\0", 8)) {
                return self::isPublic((string) inet_ntop(substr($packed, 12)));
            }

            if ($packed[0] === "\xff") {
                return false; // multicast
            }
        } elseif ((ord($packed[0]) & 0xF0) === 0xE0) {
            return false; // multicast, 224.0.0.0/4
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * Refuses a link that is not https on the default port, carries user info, or names an address
     * that is not public. A host name is checked once cURL connects (see fetch()).
     */
    private function check(string $url): void
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host']) || $parts['host'] === ''
            || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            throw new MediaDownloadFailed('link');
        }

        $literal = trim($parts['host'], '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false && ! self::isPublic($literal)) {
            throw new MediaDownloadFailed('address');
        }
    }

    /**
     * @param  array<string, mixed>  $evidence
     */
    private function checkHeaders(ResponseInterface $response, string $type, array &$evidence): void
    {
        $evidence['status'] = $response->getStatusCode();

        if (in_array($response->getStatusCode(), self::REDIRECTS, true)) {
            return; // only its Location is read
        }

        if ($response->getStatusCode() !== 200) {
            throw new MediaDownloadFailed('status'); // stop before its body
        }

        $contentType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
        $valid = preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~', $contentType) === 1;
        $evidence['content_type'] = $valid ? $contentType : null;
        $length = $response->getHeaderLine('Content-Length');

        if ($length !== '' && ctype_digit($length) && (strlen($length) > 12 || (int) $length > $this->maxBytes)) {
            throw new MediaDownloadFailed('too_big');
        }

        $suits = match ($type) {
            'image' => $valid && str_starts_with($contentType, 'image/'),
            'video' => $valid && str_starts_with($contentType, 'video/'),
            default => true,
        };

        if (! $suits) {
            throw new MediaDownloadFailed('type');
        }

        $evidence['content_type'] ??= 'application/octet-stream';
    }

    private function next(string $url, string $location): string
    {
        try {
            return (string) UriResolver::resolve(new Uri($url), new Uri($location));
        } catch (Throwable) {
            throw new MediaDownloadFailed('redirects');
        }
    }

    /**
     * A refusal thrown in on_headers comes back wrapped; anything else is a refused address (the
     * connection check aborted), a body cut at the cap, a name that does not resolve (cURL 6), a
     * timeout (cURL 28) or another failure ("network"), never thrown on to the sender.
     */
    private function transferFailure(Throwable $e, CappedStream $sink, bool $refusedAddress): MediaDownloadFailed
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof MediaDownloadFailed) {
                return $cause;
            }
        }

        if ($refusedAddress) {
            return new MediaDownloadFailed('address');
        }

        if ($sink->overflowed()) {
            return new MediaDownloadFailed('too_big');
        }

        $errno = $e instanceof TransferException && method_exists($e, 'getHandlerContext') ? ($e->getHandlerContext()['errno'] ?? null) : null;

        return new MediaDownloadFailed(match (true) {
            $errno === 6 || str_contains($e->getMessage(), 'cURL error 6:') => 'dns',
            $errno === 28 || str_contains($e->getMessage(), 'cURL error 28:') => 'timeout',
            default => 'network',
        });
    }

    /**
     * The link's file name for Meta (a file's name shows in the chat): letters, digits, dot, dash
     * and underscore only; the type when nothing is left.
     */
    private static function fileName(string $url, string $type): string
    {
        $name = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH)));
        $name = trim((string) preg_replace('~[^A-Za-z0-9._-]+~', '_', $name), '._');

        return $name === '' ? $type : substr($name, -self::MAX_FILE_NAME);
    }

    /**
     * A php://temp stream that takes at most maxBytes: past that, write() takes nothing, which
     * makes cURL stop the transfer, and overflowed() says so.
     */
    private function sink(): CappedStream
    {
        return new CappedStream(Utils::streamFor(Utils::tryFopen('php://temp', 'w+')), $this->maxBytes);
    }
}
