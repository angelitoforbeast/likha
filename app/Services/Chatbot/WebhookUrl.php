<?php

namespace App\Services\Chatbot;

/**
 * The safety check of a webhook URL, at save time and again at send time (a host can be pointed elsewhere after it was
 * saved). Only https, no user or password in the URL, and a host whose every address is globally routable: a private,
 * loopback, link-local, shared (CGNAT) or reserved address would let a saved URL reach the server's own network.
 */
class WebhookUrl
{
    public const MAX = 500;

    public function __construct(private WebhookHosts $hosts)
    {
    }

    /**
     * @return array{problem: ?string, host: string, port: int, ip: ?string} problem null = allowed; ip = the address to pin
     *         the connection to (the first checked one)
     */
    public function check(string $url): array
    {
        $out = ['problem' => null, 'host' => '', 'port' => 443, 'ip' => null];
        $url = trim($url);
        $parts = parse_url($url);
        if ($url === '' || mb_strlen($url) > self::MAX || !is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || preg_match('/\s/', $url)) {
            return ['problem' => 'Only an https:// link is allowed (at most ' . self::MAX . ' characters).'] + $out;
        }
        if (isset($parts['user']) || isset($parts['pass'])) return ['problem' => 'The link cannot have a user or password in it; use the key.'] + $out;
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($host === '') return ['problem' => 'Only an https:// link with a host is allowed.'] + $out;
        $out['host'] = $host;
        $out['port'] = (int) ($parts['port'] ?? 443);

        // An IP in the link is checked as it is, never looked up.
        $literal = trim($host, '[]');
        $ips = filter_var($literal, FILTER_VALIDATE_IP) ? [$literal] : $this->hosts->resolve($host);
        if (!$ips) return ['problem' => 'The host does not resolve to an address.'] + $out;
        foreach ($ips as $ip) {
            if (!self::public($ip)) return ['problem' => 'The host points to a private or local address (' . $ip . '), which is not allowed.'] + $out;
        }
        $out['ip'] = $ips[0];

        return $out;
    }

    public function problem(string $url): ?string
    {
        return $this->check($url)['problem'];
    }

    /** A globally routable address: not private, loopback, link-local, shared, documentation or otherwise reserved. */
    public static function public(string $ip): bool
    {
        $ip = trim($ip, '[]');
        // An IPv4-mapped IPv6 address (::ffff:10.0.0.1) reaches the IPv4 address: check that one.
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m)) $ip = $m[1];
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) $flags |= FILTER_FLAG_GLOBAL_RANGE;
        if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) return false;
        // The shared range (100.64.0.0/10) is not routable on the internet either.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $n = ip2long($ip);
            if ($n !== false && ($n & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000)) return false;
        }

        return true;
    }
}
