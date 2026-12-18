<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Helper;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

final class ClientIpHelper
{
    // A client with IPv6 owns a whole /64 network and could take a new address for every request.
    private const int IPV4_ANONYMIZED_BYTES = 0;
    private const int IPV6_ANONYMIZED_BYTES = 8;

    /**
     * A request without a client IP gets an empty key, so all such requests share one limit.
     */
    public static function createNetworkKey(?Request $request): string
    {
        $clientIp = $request?->getClientIp();
        if (null === $clientIp) {
            return '';
        }

        // @phpstan-ignore anzu.namedArguments (Symfony 7 reads the byte counts by position, its signature does not declare them)
        return IpUtils::anonymize($clientIp, self::IPV4_ANONYMIZED_BYTES, self::IPV6_ANONYMIZED_BYTES);
    }
}
