<?php

namespace App\Ical;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Which ports and addresses a feed may be downloaded from: the web ports, at public addresses.
 *
 * No setting relaxes it. It is not final, so that tests can reach a server on loopback.
 */
class FeedTargetPolicy
{
    private const PORTS = [80, 443];

    /** A platform address of Azure inside public space. */
    private const AZURE_PLATFORM_ADDRESS = '168.63.129.16';

    private const GLOBAL_UNICAST_IPV6 = '2000::/3';

    /** Inside global unicast, but not public hosts: IETF assignments and documentation. */
    private const RESERVED_IPV6 = ['2001::/23', '3fff::/20'];

    public function allowsPort(int $port): bool
    {
        return in_array($port, self::PORTS, true);
    }

    /**
     * IPv4 must be outside every reserved range. IPv6 must also be global unicast, which refuses
     * the forms that embed an IPv4 address (mapped, NAT64), even a public one.
     */
    public function allowsAddress(#[\SensitiveParameter] string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $ip !== self::AZURE_PLATFORM_ADDRESS && ! IpUtils::checkIp($ip, IpUtils::PRIVATE_SUBNETS);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return IpUtils::checkIp($ip, self::GLOBAL_UNICAST_IPV6)
                && ! IpUtils::checkIp($ip, [...IpUtils::PRIVATE_SUBNETS, ...self::RESERVED_IPV6]);
        }

        return false;
    }
}
