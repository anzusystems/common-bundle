<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model;

use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use DateTimeImmutable;

final readonly class ApiLogHourlyGroup
{
    public const int USER_AGENTS_MAX = 1_000;
    public const int COUNTRIES_MAX = 100;
    public const int ASNS_MAX = 100;
    public const int IPS_MAX = 10;
    public const int INVALID_SECRET_IPS_MAX = 100;
    public const int CONTEXT_IDS_MAX = 5;
    public const int FAILURE_REASONS_MAX = 20;

    /**
     * @param list<ApiLogValueCount> $failureReasons
     * @param list<string> $contextIds
     * @param list<ApiLogValueCount> $ips
     * @param list<ApiLogValueCount> $invalidSecretIps the IPs of the authFailure records with the reason invalidSecret
     * @param list<ApiLogValueCount> $countries
     * @param list<ApiLogValueCount> $asns
     * @param list<ApiLogValueCount> $userAgents
     */
    public function __construct(
        public DateTimeImmutable $hour,
        public ApiLogChannel $channel,
        public ?ApiLogSubject $subject,
        public ?ApiLogCredential $credential,
        public ?string $operation,
        public ?int $userId,
        public ?ApiLogClient $client,
        public DateTimeImmutable $lastAt,
        public int $toolCalls,
        public int $writes,
        public int $confirmations,
        public int $errors,
        public int $denied,
        public int $limited,
        public int $durationMsSum,
        public int $durationMsMax,
        public int $responseBytesSum,
        public array $failureReasons,
        public array $contextIds,
        public int $distinctIps,
        public array $ips,
        public array $invalidSecretIps,
        public array $countries,
        public array $asns,
        public array $userAgents,
    ) {
    }
}
