<?php

namespace App\Services\SiteRead;

/**
 * Spec 357 section 4: the opaque Replies cursor. Signed with a key derived from K and "cursor-v1", and bound to the
 * site, gateway, actor, date and status of the request, so it can't be replayed for another day, filter, account or
 * site, or edited to move the window. It expires 15 minutes after it was given.
 *
 * Spec 360: with a Page list it also carries the list's hash (`p`), so it works only with the same list. A cursor
 * without `p` (a whole-site read, before or after spec 360) pages a whole-site read only, never a scoped one.
 */
final class ReplyCursor
{
    public const TTL = 900;
    /** Spec 360: the list hash adds about 100 characters (real cursors are about 380). */
    public const MAX_LENGTH = 512;

    public static function make(string $cursorKey, array $scope, int $upper, int $last): string
    {
        // `p` only with a list, so a whole-site cursor stays exactly as in 357.
        $pages = ($scope['pages'] ?? '') !== '' ? ['p' => $scope['pages']] : [];
        $payload = rtrim(strtr(base64_encode(json_encode([
            'v' => 1, 's' => $scope['site'], 'g' => $scope['gateway'], 'a' => $scope['actor'], 'd' => $scope['date'], 'st' => $scope['status'],
        ] + $pages + [
            'u' => $upper, 'l' => $last, 'e' => now()->getTimestamp() + self::TTL,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $payload . '.' . hash_hmac('sha256', $payload, $cursorKey);
    }

    /**
     * The window [upper, last) of a valid cursor for this exact scope, or null (the caller answers 422).
     * @return array{0: int, 1: int}|null
     */
    public static function open(string $cursorKey, string $cursor, array $scope): ?array
    {
        if (strlen($cursor) > self::MAX_LENGTH || !preg_match('/^([A-Za-z0-9_-]{1,440})\.([0-9a-f]{64})$/D', $cursor, $m)) return null;
        if (!hash_equals(hash_hmac('sha256', $m[1], $cursorKey), $m[2])) return null;
        $json = base64_decode(strtr($m[1], '-_', '+/'), true);
        $c = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($c) || ($c['v'] ?? null) !== 1) return null;
        foreach (['s' => 'site', 'g' => 'gateway', 'a' => 'actor', 'd' => 'date', 'st' => 'status'] as $k => $name) {
            if (!isset($c[$k]) || !is_string($c[$k]) || $c[$k] !== $scope[$name]) return null;
        }
        $p = $c['p'] ?? '';
        if (!is_string($p) || !hash_equals($scope['pages'] ?? '', $p)) return null;
        $now = now()->getTimestamp();
        if (!is_int($c['u'] ?? null) || !is_int($c['l'] ?? null) || !is_int($c['e'] ?? null)) return null;
        if ($c['e'] <= $now || $c['e'] > $now + self::TTL || $c['l'] <= 0 || $c['l'] > $c['u']) return null;

        return [$c['u'], $c['l']];
    }
}
