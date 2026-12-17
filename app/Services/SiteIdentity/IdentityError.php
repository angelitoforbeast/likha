<?php

namespace App\Services\SiteIdentity;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Spec 379: one refusal of the identity API, rendered as {error, message} (+ extra fields, e.g. the current chart on a
 * stale write). Never reported: the message is for people and holds no request data beyond what the case names.
 */
final class IdentityError extends RuntimeException
{
    public const MESSAGES = [
        'not_found' => 'Not found.',
        'unauthorized' => 'The request could not be verified.',
        'invalid_credentials' => 'Invalid credentials.',
        'too_many_attempts' => 'Too many sign-in attempts. Try again later.',
        'slow_down' => 'Too many requests. Try again in a minute.',
        'forbidden' => "You can't do this.",
        'ceo_protected' => "Only a CEO can change a CEO's account.",
        'owner_protected' => "Only the Owner can change the Owner's account or give the Owner role.",
        'owner_taken' => 'This company already has an active Owner. A company has one Owner.',
        'email_taken' => 'This email is already used by another account.',
        'last_ceo' => 'The company must keep at least one active CEO or Owner.',
        'google_taken' => 'This Google account is already linked to another person.',
        'not_linked' => 'This Google account is not linked to a site account.',
        'stale_chart' => 'Someone else changed the chart. Reload.',
        'chart_unreadable' => "The chart can't be read.",
        'chart_too_large' => 'The chart is too large to save. Shorten some titles or remove boxes.',
        'box_missing' => 'This box is no longer in the chart. Reload.',
        // Spec 392: sign-on/match found no account of the signing company with that email.
        'no_account' => 'This site has no account for you.',
        // Spec 389: pages of another team were given to a team; the answer lists them (`held`) and asks to confirm.
        'pages_held' => 'Some of these pages are in another team. Move them to this team?',
        'idempotency_conflict' => 'This request key was already used for another account.',
        // Spec 419 amendment 3: a batch of role changes with a refused row; nothing was saved (`refusals` lists them).
        'roles_refused' => 'Nothing was saved. Some of these role changes are not allowed.',
        // Spec 414: company sign-up and its approval (CompanySignup, SignupRefused).
        'account_exists' => 'This Gmail is already used by an account.',
        'request_pending' => 'This Gmail already has a request waiting for approval.',
        'not_pending' => 'This request is no longer waiting for approval.',
        'cannot_approve' => 'This company can not be approved on this server.',
        'too_large' => 'The request is too large.',
        'unavailable' => 'The site could not answer. Try again.',
    ];

    public const STATUS = [
        'not_found' => 404, 'unauthorized' => 401, 'invalid_credentials' => 401, 'not_linked' => 401, 'too_many_attempts' => 429,
        'slow_down' => 429, 'forbidden' => 403, 'ceo_protected' => 403, 'owner_protected' => 403, 'owner_taken' => 422, 'company_inactive' => 403, 'ip_not_allowed' => 403,
        'email_taken' => 422, 'invalid' => 422, 'last_ceo' => 422, 'chart_refused' => 422, 'chart_unreadable' => 422, 'chart_too_large' => 422,
        'idempotency_conflict' => 422, 'roles_refused' => 422, 'google_taken' => 409, 'stale_chart' => 409, 'box_missing' => 404, 'no_account' => 404, 'pages_held' => 422, 'too_large' => 413,
        'unavailable' => 503, 'account_exists' => 409, 'request_pending' => 409, 'not_pending' => 409, 'cannot_approve' => 409,
    ];

    /** @param array<string, mixed> $extra */
    public function __construct(public readonly string $errorCode, ?string $text = null, public readonly array $extra = [])
    {
        parent::__construct($text ?? (self::MESSAGES[$errorCode] ?? 'Not allowed.'));
    }

    public static function invalid(string $message): self
    {
        return new self('invalid', $message);
    }

    public function status(): int
    {
        return self::STATUS[$this->errorCode] ?? 422;
    }

    public function render(): JsonResponse
    {
        return IdentityResponse::json(['error' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra, $this->status());
    }

    public function report(): bool
    {
        return true; // handled: nothing goes to the log
    }
}
