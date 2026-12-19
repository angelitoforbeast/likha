<?php

namespace App\Services\Bookings;

use RuntimeException;

/**
 * Spec 412: a refused booking action, with a short reason for people (the flow's failed port, the screens, the bot). The
 * message never holds customer text. Codes: invalid (422), taken (409, the time was just booked), outside_hours (409, not
 * an open time), not_found (404), forbidden (403), off (422, bookings are off for the page or the company is not an
 * Appointments company), clashes (409, an hours change would leave bookings outside the hours; `extra` lists them),
 * stale (409, spec 444: the form is older than the booking's last change).
 */
final class BookingError extends RuntimeException
{
    public const STATUS = ['invalid' => 422, 'taken' => 409, 'outside_hours' => 409, 'not_found' => 404, 'forbidden' => 403, 'off' => 422, 'clashes' => 409, 'stale' => 409];

    public function __construct(public readonly string $errorCode, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public static function invalid(string $message): self
    {
        return new self('invalid', $message);
    }

    public function status(): int
    {
        return self::STATUS[$this->errorCode] ?? 422;
    }

    /** @return array{error: string, reason: string} */
    public function body(): array
    {
        return ['error' => $this->errorCode, 'reason' => $this->getMessage()] + $this->extra;
    }

    public function report(): bool
    {
        return true; // handled: nothing goes to the log
    }
}
