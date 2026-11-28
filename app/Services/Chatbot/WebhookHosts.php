<?php

namespace App\Services\Chatbot;

/**
 * The DNS look-up of a webhook host (A and AAAA), its own class so a test can give fixed answers. An IP literal is its own
 * answer. An empty list means the host does not resolve.
 */
class WebhookHosts
{
    /** @return array<int, string> the addresses of $host */
    public function resolve(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) return [$host];

        $out = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $r) {
            if (isset($r['ip'])) $out[] = (string) $r['ip'];
            if (isset($r['ipv6'])) $out[] = (string) $r['ipv6'];
        }
        if (!$out) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) $out = $v4;
        }

        return array_values(array_unique($out));
    }
}
