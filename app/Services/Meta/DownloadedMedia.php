<?php

namespace App\Services\Meta;

use Psr\Http\Message\StreamInterface;

/**
 * Spec 105: a media link's file as MediaDownload fetched it. The caller closes $body.
 */
final readonly class DownloadedMedia
{
    /**
     * @param  string  $contentType  the response's, checked against the attachment's type
     * @param  string  $fileName  the link's file name, made safe
     * @param  array{status: ?int, ttfb_ms: ?int, ms: ?int, bytes: ?int, content_type: ?string}  $evidence  for the log line
     */
    public function __construct(
        public StreamInterface $body,
        public string $contentType,
        public string $fileName,
        public array $evidence,
    ) {}
}
