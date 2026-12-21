<?php

namespace App\Services\Meta;

use RuntimeException;

/**
 * A failed Graph API call. Never chained; the message names the endpoint and Meta's numeric error
 * code and subcode only: never Meta's error text, a token or a URL, so every log line that prints
 * it stays as it was.
 *
 * Spec 070: Meta's own explanation (`message`, `error_user_title`, `error_user_msg`) and its
 * `fbtrace_id` ride beside the message as separate fields, masked (see mask()), because a code
 * Meta does not document (#2022 subcode 1404132) can only be told apart by that text.
 */
class GraphException extends RuntimeException
{
    private const MAX_CODE = 2_147_483_647;

    /** Spec 070: each kept text is cut to this many characters. */
    public const MAX_TEXT = 200;

    /**
     * Meta's throttling codes: 4 app limit, 17 user limit, 32 Page limit, 613 calls in a time
     * window, 80006 Messenger rate limit.
     */
    public const RATE_LIMIT_CODES = [4, 17, 32, 613, 80006];

    public function __construct(
        string $message = '',
        public readonly ?int $metaCode = null,
        public readonly ?int $metaSubcode = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $transient = false,
        public readonly ?string $network = null,
        public readonly bool $namesAttachment = false,
        public readonly ?string $metaMessage = null,
        public readonly ?string $metaUserTitle = null,
        public readonly ?string $metaUserMsg = null,
        public readonly ?string $fbtraceId = null,
    ) {
        parent::__construct($message);
    }

    /**
     * The failure of one endpoint, with Meta's error.code, error.error_subcode and is_transient
     * from the (untrusted) response body; codes outside 0..2147483647 or not integers are null,
     * so storing them can never throw.
     *
     * Spec 064: whether Meta's error text names the attachment, so a refused attachment id can be
     * told from other code-100 errors.
     *
     * Spec 070: Meta's texts and fbtrace_id, masked, on their own fields (never in the message).
     *
     * @param  array<mixed>|null  $body
     */
    public static function make(string $endpoint, ?array $body = null, ?int $httpStatus = null): self
    {
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = self::code($error['code'] ?? null);
        $subcode = self::code($error['error_subcode'] ?? null);
        $namesAttachment = is_string($error['message'] ?? null) && stripos($error['message'], 'attachment') !== false;

        $message = sprintf('%s failed (code %s%s)', $endpoint, $code ?? 'none', $subcode === null ? '' : ", subcode {$subcode}");

        return new self(
            $message, $code, $subcode, $httpStatus, ($error['is_transient'] ?? false) === true,
            namesAttachment: $namesAttachment,
            metaMessage: self::mask($error['message'] ?? null),
            metaUserTitle: self::mask($error['error_user_title'] ?? null),
            metaUserMsg: self::mask($error['error_user_msg'] ?? null),
            fbtraceId: self::traceId($error['fbtrace_id'] ?? null),
        );
    }

    /**
     * No HTTP answer. `$kind` is "connect" when nothing reached Meta (DNS, refused), so a retry
     * cannot double a message, and "timeout" (or "other") when it may have. The message stays the
     * one of a failure without a code.
     */
    public static function network(string $endpoint, string $kind): self
    {
        return new self("{$endpoint} failed (code none)", network: $kind);
    }

    /**
     * Whether a send that failed this way may be tried again (spec 007, the gateway's rule):
     * Meta's throttling, a 5xx, an error Meta flags transient, or a connection that never reached
     * Meta. A timeout is not retried: Meta may already have delivered the message.
     */
    public function isRetryable(): bool
    {
        return in_array($this->metaCode, self::RATE_LIMIT_CODES, true)
            || ($this->httpStatus !== null && $this->httpStatus >= 500)
            || $this->transient
            || $this->network === 'connect';
    }

    /**
     * Spec 070: Meta's masked explanation as a failed send stores it, or null when Meta gave none
     * of it, so a failure without text stores nothing new.
     *
     * @return array{message: ?string, user_title: ?string, user_msg: ?string, fbtrace_id: ?string}|null
     */
    public function metaError(): ?array
    {
        $error = [
            'message' => $this->metaMessage,
            'user_title' => $this->metaUserTitle,
            'user_msg' => $this->metaUserMsg,
            'fbtrace_id' => $this->fbtraceId,
        ];

        return array_filter($error, fn ($value) => $value !== null) === [] ? null : $error;
    }

    private static function code(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_CODE ? $value : null;
    }

    /**
     * Spec 070: Meta's text goes to client sites, so nothing that could identify a person or open
     * an account leaves with it. URLs are removed (their query can carry a token); a named secret
     * with its value (access_token=…, "client_secret":"…"), a Meta token (EAA…) and any other long
     * opaque string with a digit (hex proofs, keys) become "[token]"; runs of 6+ digits (PSIDs,
     * Page and app ids) become "N". Control characters and runs of whitespace become one space.
     * Then the text is cut to MAX_TEXT characters. A non-string, or a text masking empties, is null.
     */
    private static function mask(mixed $text): ?string
    {
        if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        $text = preg_replace([
            '~\b(?:https?|ftp)://\S*|\bwww\.\S+~i',
            '~\b[\w-]*(?:token|secret|proof|password)(?:=|["\']\s*:\s*["\']?)[^\s"\'&,;]*~i',
            '~\bEAA[A-Za-z0-9]{10,}|\b(?=[A-Za-z0-9_\-]*\d)[A-Za-z0-9_\-]{32,}~',
            '~\d{6,}~',
            '~[\p{Cc}\p{Z}\s]+~u',
        ], ['', '[token]', '[token]', 'N', ' '], $text) ?? '';

        $text = trim(mb_substr(trim($text), 0, self::MAX_TEXT));

        return $text === '' ? null : $text;
    }

    /**
     * Meta's fbtrace_id is an opaque id (letters, digits, - _ / + =) that Meta support asks for;
     * any other shape is null, and a long one is cut like the texts. Public for spec 071, whose
     * successful events answer carries one too.
     */
    public static function traceId(mixed $value): ?string
    {
        return is_string($value) && preg_match('~^[A-Za-z0-9_\-/+=]+$~', $value) === 1 ? substr($value, 0, self::MAX_TEXT) : null;
    }
}
