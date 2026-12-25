<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Host;

/**
 * Whether an IP address is on the public internet.
 *
 * PHP's FILTER_FLAG_NO_PRIV_RANGE and FILTER_FLAG_NO_RES_RANGE leave gaps:
 * carrier-grade NAT (100.64.0.0/10), benchmarking (198.18.0.0/15), the
 * documentation ranges, and every IPv6 form that carries an IPv4 address
 * inside it. This follows IANA's special-purpose registries instead: IPv4 is
 * public unless it is in one of the ranges below, and IPv6 only in global
 * unicast (2000::/3) outside its special blocks. An IPv4-mapped (::ffff:0:0/96)
 * or NAT64 (64:ff9b::/96) address is judged by the IPv4 address inside it.
 */
final class PublicAddress
{
    private const NOT_PUBLIC_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    private const NOT_PUBLIC_V6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    public static function isPublic(string $ip): bool
    {
        $bin = @inet_pton($ip);

        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 4) {
            return ! self::inAny($bin, self::NOT_PUBLIC_V4);
        }

        // An IPv4 address inside IPv6: mapped, or translated by NAT64.
        foreach (['::ffff:0:0/96', '64:ff9b::/96'] as $wrapper) {
            if (self::in($bin, $wrapper)) {
                return self::isPublic((string) inet_ntop(substr($bin, 12)));
            }
        }

        return self::in($bin, '2000::/3') && ! self::inAny($bin, self::NOT_PUBLIC_V6);
    }

    /** @param list<string> $ranges */
    private static function inAny(string $bin, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::in($bin, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function in(string $bin, string $range): bool
    {
        [$net, $bits] = explode('/', $range);
        $net = (string) inet_pton($net);

        if (strlen($net) !== strlen($bin)) {
            return false;
        }

        $bytes = intdiv((int) $bits, 8);
        $rest = (int) $bits % 8;

        if (substr($bin, 0, $bytes) !== substr($net, 0, $bytes)) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($bin[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
    }
}
