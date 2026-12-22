<?php

namespace App\Services\Meta;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * Spec 105: a stream that takes at most $max bytes. Past that, write() takes nothing more, which
 * makes cURL stop the transfer (it treats a short write as an error), and overflowed() says so.
 */
final class CappedStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private int $written = 0;

    private bool $overflowed = false;

    public function __construct(private StreamInterface $stream, private int $max) {}

    public function write(string $string): int
    {
        $room = $this->max - $this->written;

        if ($this->overflowed || strlen($string) > $room) {
            $this->overflowed = true;

            return 0;
        }

        $this->written += $this->stream->write($string);

        return strlen($string);
    }

    public function overflowed(): bool
    {
        return $this->overflowed;
    }

    public function written(): int
    {
        return $this->written;
    }
}
