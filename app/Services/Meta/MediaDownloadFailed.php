<?php

namespace App\Services\Meta;

use RuntimeException;

/**
 * Spec 105: a media download refused or failed. $reason says which rule or failure ended it
 * (link, dns, address, redirects, timeout, network, status, too_big, type, empty, unsupported); $evidence
 * is what was seen until then. Never the link itself.
 */
final class MediaDownloadFailed extends RuntimeException
{
    /** @var array{status: ?int, ttfb_ms: ?int, ms: ?int, bytes: ?int, content_type: ?string}|array{} */
    public array $evidence = [];

    public function __construct(public readonly string $reason)
    {
        parent::__construct("media download failed ({$reason})");
    }

    /**
     * @param  array{status: ?int, ttfb_ms: ?int, ms: ?int, bytes: ?int, content_type: ?string}  $evidence
     */
    public function with(array $evidence): self
    {
        $this->evidence = $evidence;

        return $this;
    }
}
