<?php

declare(strict_types=1);

namespace HetznerDnsapiProxy;

class IpUtil
{
    /**
     * Rewrite an address into its canonical form (RFC 5952), collapsing
     * IPv6 zero groups and lowercasing hex digits:
     *
     *   2001:0db8:3c4d:0000:0000:0000:0000:01ff -> 2001:db8:3c4d::1ff
     *
     * IPv4 is returned unchanged, as is anything that is not an address, so
     * this is safe to apply to a value before it has been validated. The
     * operation is idempotent.
     */
    public static function canonicalize(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }

        $canonical = @inet_ntop($packed);

        return $canonical === false ? $ip : $canonical;
    }

    /**
     * Key for rate limiting and lockout. IPv6 clients are grouped by /64, the
     * usual size of one subscriber's network, so rotating addresses inside
     * it does not get around the limits. IPv4-mapped IPv6 is one IPv4 client.
     */
    public static function limitKey(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $packed = (string) inet_pton($ip);
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
