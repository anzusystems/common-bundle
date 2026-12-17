<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Domain\ApiUsage\Factory;

use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageBreakdown;
use AnzuSystems\CommonBundle\Domain\ApiUsage\Model\ApiUsageValueCount;
use AnzuSystems\CommonBundle\Entity\AbstractApiUsageHourly;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;
use AnzuSystems\CommonBundle\Log\Resolver\UserAgentFamilyResolver;
use AnzuSystems\SerializerBundle\Exception\SerializerException;
use AnzuSystems\SerializerBundle\Serializer;
use Doctrine\Common\Collections\Collection;

final readonly class ApiUsageHourlyFactory
{
    // Values of the auth bundle McpTokenFailureReason, which this bundle cannot see; its test compares them.
    public const string MISSING_TOKEN_FAILURE_REASON = 'missingToken';
    public const array UNKNOWN_TOKEN_FAILURE_REASONS = ['malformedToken', 'unknownToken', 'legacyTokenRejected'];

    /**
     * @param class-string<AbstractApiUsageHourly> $entityClass
     */
    public function __construct(
        private string $entityClass,
        private UserAgentFamilyResolver $userAgentFamilyResolver,
        private Serializer $serializer,
    ) {
    }

    /**
     * @param Collection<int, ApiLogHourlyGroup> $groups
     *
     * @return Collection<int, AbstractApiUsageHourly>
     */
    public function createFromGroups(Collection $groups): Collection
    {
        return $groups
            ->map($this->createFromGroup(...))
            ->filter($this->hasCounts(...));
    }

    /**
     * @throws SerializerException
     */
    private function createFromGroup(ApiLogHourlyGroup $group): AbstractApiUsageHourly
    {
        $row = new $this->entityClass();

        return $row
            ->setHour($group->hour)
            ->setChannel($group->channel)
            ->setSubjectType($group->subject?->type)
            ->setSubjectId($group->subject?->id)
            ->setCredentialType($group->credential?->type)
            ->setCredentialId($group->credential?->id)
            ->setOperation($group->operation)
            ->setCredentialName($group->credential?->name)
            ->setCredentialClientId($group->credential?->clientId)
            ->setClientName($group->client?->name)
            ->setCalls($group->toolCalls)
            ->setWrites($group->writes)
            ->setConfirmations($group->confirmations)
            ->setErrors($group->errors)
            ->setDenied($group->denied)
            ->setLimited($group->limited)
            ->setAuthFailures($this->sumFailureReasons(
                group: $group,
                isCounted: static fn (string $reason): bool => self::MISSING_TOKEN_FAILURE_REASON !== $reason,
            ))
            ->setUnknownTokenFailures($this->sumFailureReasons(
                group: $group,
                isCounted: static fn (string $reason): bool => in_array(needle: $reason, haystack: self::UNKNOWN_TOKEN_FAILURE_REASONS, strict: true),
            ))
            ->setDistinctIps($group->distinctIps)
            ->setDurationMsSum($group->durationMsSum)
            ->setDurationMsMax($group->durationMsMax)
            ->setResponseBytesSum($group->responseBytesSum)
            ->setBreakdown($this->createBreakdown($group))
            ->setLastSeenAt($group->lastAt);
    }

    private function hasCounts(AbstractApiUsageHourly $row): bool
    {
        return $row->getCalls() > 0
            || $row->getWrites() > 0
            || $row->getConfirmations() > 0
            || $row->getErrors() > 0
            || $row->getDenied() > 0
            || $row->getLimited() > 0
            || $row->getAuthFailures() > 0
            || $row->getUnknownTokenFailures() > 0;
    }

    /**
     * @param callable(string): bool $isCounted
     */
    private function sumFailureReasons(ApiLogHourlyGroup $group, callable $isCounted): int
    {
        $sum = 0;
        foreach ($group->failureReasons as $failureReason) {
            if (is_string($failureReason->value) && $isCounted($failureReason->value)) {
                $sum += $failureReason->count;
            }
        }

        return $sum;
    }

    /**
     * @return array<string, list<array{value: string|null, count: int}>>
     *
     * @throws SerializerException
     */
    private function createBreakdown(ApiLogHourlyGroup $group): array
    {
        /** @var array<string, list<array{value: string|null, count: int}>> */
        return $this->serializer->toArray(new ApiUsageBreakdown(
            countries: $this->createTopValueCounts(valueCounts: $group->countries, limit: ApiUsageBreakdown::COUNTRIES_MAX),
            asns: $this->createTopValueCounts(valueCounts: $group->asns, limit: ApiUsageBreakdown::ASNS_MAX),
            userAgentFamilies: $this->createTopValueCounts(
                valueCounts: $this->mergeUserAgentFamilies($group->userAgents),
                limit: ApiUsageBreakdown::USER_AGENT_FAMILIES_MAX,
            ),
        ));
    }

    /**
     * @param list<ApiLogValueCount> $userAgents
     *
     * @return list<ApiLogValueCount>
     */
    private function mergeUserAgentFamilies(array $userAgents): array
    {
        $counts = [];
        foreach ($userAgents as $userAgent) {
            $family = $this->userAgentFamilyResolver->resolve(is_string($userAgent->value) ? $userAgent->value : null);
            $counts[$family] = ($counts[$family] ?? 0) + $userAgent->count;
        }

        return array_map(
            static fn (int|string $family, int $count): ApiLogValueCount => new ApiLogValueCount(value: (string) $family, count: $count),
            array_keys($counts),
            $counts,
        );
    }

    /**
     * @param list<ApiLogValueCount> $valueCounts
     *
     * @return list<ApiUsageValueCount>
     */
    private function createTopValueCounts(array $valueCounts, int $limit): array
    {
        usort(
            $valueCounts,
            static fn (ApiLogValueCount $first, ApiLogValueCount $second): int => [$second->count, (string) $first->value]
                <=> [$first->count, (string) $second->value],
        );

        return array_map(
            static fn (ApiLogValueCount $valueCount): ApiUsageValueCount => new ApiUsageValueCount(
                value: null === $valueCount->value ? null : (string) $valueCount->value,
                count: $valueCount->count,
            ),
            array_slice(array: $valueCounts, offset: 0, length: $limit),
        );
    }
}
