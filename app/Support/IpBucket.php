<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The key to count one sender's requests by. An IPv6 subscriber holds a whole /64, so a limit on
 * the single address would be no limit.
 */
final class IpBucket
{
    public static function for(?string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);

        if ($packed === false || strlen($packed) !== 16) {
            return (string) $ip;
        }

        // IPv4 written as IPv6: its /64 would be the whole IPv4 internet.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop(substr($packed, 12));
        }

        return bin2hex(substr($packed, 0, 8)).'/64';
    }
}
