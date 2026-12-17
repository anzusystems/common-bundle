<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Factory;

use AnzuSystems\CommonBundle\ApiFilter\ApiParams;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogAuthFailureFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogCallFilter;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use BackedEnum;
use DateMalformedStringException;
use DateTimeImmutable;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final readonly class ApiLogFilterFactory
{
    public const int CONTEXT_IDS_MAX = 50;
    public const int LIMIT_MIN = 1;
    public const int LIMIT_MAX = 100;
    public const string ERROR_UNSUPPORTED_FILTER = 'Unsupported filter "%s" of the API log.';
    public const string ERROR_UNSUPPORTED_ORDER = 'Unsupported order "%s" of the API log.';
    public const string ERROR_INVALID_VALUE = 'Invalid value of the filter "%s" of the API log.';
    public const string ERROR_TOO_MANY_VALUES = 'The filter "%s" of the API log takes at most %d values.';
    public const string ERROR_INVALID_LIMIT = 'The limit of the API log must be between %d and %d.';
    public const string ERROR_INVALID_OFFSET = 'The offset of the API log must not be negative.';

    private const string FILTER_CHANNEL = ApiLog::FIELD_CHANNEL;
    private const string FILTER_DATETIME = ApiLog::FIELD_DATETIME;
    private const string FILTER_USER_ID = ApiLog::FIELD_USER_ID;
    private const string FILTER_CREDENTIAL_TYPE = ApiLog::FIELD_CREDENTIAL_TYPE;
    private const string FILTER_CREDENTIAL_ID = ApiLog::FIELD_CREDENTIAL_ID;
    private const string FILTER_CREDENTIAL_NAME = ApiLog::FIELD_CREDENTIAL_NAME;
    private const string FILTER_OPERATION = ApiLog::FIELD_OPERATION;
    private const string FILTER_IP = ApiLog::FIELD_IP;
    private const string FILTER_OUTCOME = ApiLog::FIELD_OUTCOME;
    private const string FILTER_EVENT = ApiLog::FIELD_EVENT;
    private const string FILTER_CONTEXT_ID = ApiLog::FIELD_CONTEXT_ID;
    private const string FILTER_FAILURE_REASON = ApiLog::FIELD_FAILURE_REASON;
    private const string FILTER_NAME_FORMAT = 'filter_%s[%s]';
    private const string ORDER_NAME_FORMAT = 'order[%s]';
    private const string ORDER_DESC = 'desc';
    private const string IN_SEPARATOR = ',';
    private const string RETENTION_MODIFIER = '-%d days';

    private const array USER_CALL_FILTERS = [
        ApiParams::FILTER_EQ => [
            self::FILTER_CHANNEL,
            self::FILTER_CREDENTIAL_TYPE,
            self::FILTER_CREDENTIAL_ID,
            self::FILTER_CREDENTIAL_NAME,
            self::FILTER_OPERATION,
            self::FILTER_IP,
        ],
        ApiParams::FILTER_IN => [self::FILTER_OUTCOME, self::FILTER_EVENT, self::FILTER_CONTEXT_ID],
        ApiParams::FILTER_GTE => [self::FILTER_DATETIME],
        ApiParams::FILTER_LTE => [self::FILTER_DATETIME],
    ];
    private const array CALL_FILTERS = [
        ...self::USER_CALL_FILTERS,
        ApiParams::FILTER_EQ => [...self::USER_CALL_FILTERS[ApiParams::FILTER_EQ], self::FILTER_USER_ID],
    ];
    private const array AUTH_FAILURE_FILTERS = [
        ApiParams::FILTER_EQ => [self::FILTER_CHANNEL],
        ApiParams::FILTER_IN => [self::FILTER_FAILURE_REASON],
        ApiParams::FILTER_GTE => [self::FILTER_DATETIME],
        ApiParams::FILTER_LTE => [self::FILTER_DATETIME],
    ];

    public function createCallFilter(ApiParams $apiParams): ApiLogCallFilter
    {
        $filters = $this->readFilters(apiParams: $apiParams, allowedFilters: self::CALL_FILTERS);

        return $this->createCallFilterFromFilters(
            apiParams: $apiParams,
            filters: $filters,
            userId: $this->readInt(filters: $filters, variant: ApiParams::FILTER_EQ, field: self::FILTER_USER_ID),
        );
    }

    public function createCallFilterForUser(ApiParams $apiParams, int $userId): ApiLogCallFilter
    {
        return $this->createCallFilterFromFilters(
            apiParams: $apiParams,
            filters: $this->readFilters(apiParams: $apiParams, allowedFilters: self::USER_CALL_FILTERS),
            userId: $userId,
        );
    }

    public function createAuthFailureFilter(ApiParams $apiParams): ApiLogAuthFailureFilter
    {
        $filters = $this->readFilters(apiParams: $apiParams, allowedFilters: self::AUTH_FAILURE_FILTERS);
        $this->validateOrder(apiParams: $apiParams, allowedOrder: []);
        $now = new DateTimeImmutable();

        return new ApiLogAuthFailureFilter(
            channel: $this->readChannel($filters),
            from: $this->resolveFrom(filters: $filters, now: $now),
            until: $this->resolveUntil(filters: $filters, now: $now),
            failureReasons: $this->readList(filters: $filters, field: self::FILTER_FAILURE_REASON),
            limit: $this->readLimit($apiParams),
            offset: $this->readOffset($apiParams),
        );
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     */
    private function createCallFilterFromFilters(ApiParams $apiParams, array $filters, ?int $userId): ApiLogCallFilter
    {
        $this->validateOrder(apiParams: $apiParams, allowedOrder: [ApiLog::FIELD_ID => self::ORDER_DESC]);
        $contextIds = $this->readList(filters: $filters, field: self::FILTER_CONTEXT_ID);
        if (count($contextIds) > self::CONTEXT_IDS_MAX) {
            throw new BadRequestHttpException(sprintf(
                self::ERROR_TOO_MANY_VALUES,
                sprintf(self::FILTER_NAME_FORMAT, ApiParams::FILTER_IN, self::FILTER_CONTEXT_ID),
                self::CONTEXT_IDS_MAX,
            ));
        }
        $now = new DateTimeImmutable();

        return new ApiLogCallFilter(
            channel: $this->readChannel($filters),
            from: $this->resolveFrom(filters: $filters, now: $now),
            until: $this->resolveUntil(filters: $filters, now: $now),
            userId: $userId,
            credentialType: $this->readEnum(filters: $filters, field: self::FILTER_CREDENTIAL_TYPE, enumClass: McpAuthMethod::class),
            credentialId: $this->readInt(filters: $filters, variant: ApiParams::FILTER_EQ, field: self::FILTER_CREDENTIAL_ID),
            credentialName: $this->readString(filters: $filters, variant: ApiParams::FILTER_EQ, field: self::FILTER_CREDENTIAL_NAME),
            operation: $this->readString(filters: $filters, variant: ApiParams::FILTER_EQ, field: self::FILTER_OPERATION),
            outcomes: $this->readEnumList(filters: $filters, field: self::FILTER_OUTCOME, enumClass: ApiLogOutcome::class),
            events: $this->readEnumList(filters: $filters, field: self::FILTER_EVENT, enumClass: ApiLogEvent::class),
            contextIds: $contextIds,
            ip: $this->readString(filters: $filters, variant: ApiParams::FILTER_EQ, field: self::FILTER_IP),
            limit: $this->readLimit($apiParams),
            offset: $this->readOffset($apiParams),
        );
    }

    /**
     * @param array<string, list<string>> $allowedFilters
     *
     * @return array<string, array<string, mixed>>
     */
    private function readFilters(ApiParams $apiParams, array $allowedFilters): array
    {
        $filters = [];
        foreach ($apiParams->getFilter() as $variant => $fields) {
            if (false === is_array($fields)) {
                throw new BadRequestHttpException(sprintf(self::ERROR_UNSUPPORTED_FILTER, $variant));
            }
            foreach ($fields as $field => $value) {
                $allowedFields = $allowedFilters[$variant] ?? [];
                if (false === in_array(needle: $field, haystack: $allowedFields, strict: true)) {
                    throw new BadRequestHttpException(sprintf(self::ERROR_UNSUPPORTED_FILTER, sprintf(self::FILTER_NAME_FORMAT, $variant, $field)));
                }
                $filters[$variant][$field] = $value;
            }
        }

        return $filters;
    }

    /**
     * @param array<string, string> $allowedOrder
     */
    private function validateOrder(ApiParams $apiParams, array $allowedOrder): void
    {
        foreach ($apiParams->getOrder() as $field => $direction) {
            $allowedDirection = $allowedOrder[$field] ?? null;
            if (null === $allowedDirection || false === is_string($direction) || $allowedDirection !== strtolower($direction)) {
                throw new BadRequestHttpException(sprintf(self::ERROR_UNSUPPORTED_ORDER, sprintf(self::ORDER_NAME_FORMAT, $field)));
            }
        }
    }

    private function readLimit(ApiParams $apiParams): int
    {
        $limit = $apiParams->getLimit();
        if ($limit < self::LIMIT_MIN || $limit > self::LIMIT_MAX) {
            throw new BadRequestHttpException(sprintf(self::ERROR_INVALID_LIMIT, self::LIMIT_MIN, self::LIMIT_MAX));
        }

        return $limit;
    }

    private function readOffset(ApiParams $apiParams): int
    {
        $offset = $apiParams->getOffset();
        if ($offset < 0) {
            throw new BadRequestHttpException(self::ERROR_INVALID_OFFSET);
        }

        return $offset;
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     */
    private function readChannel(array $filters): ApiLogChannel
    {
        return $this->readEnum(filters: $filters, field: self::FILTER_CHANNEL, enumClass: ApiLogChannel::class)
            ?? ApiLogChannel::Default;
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     */
    private function resolveFrom(array $filters, DateTimeImmutable $now): DateTimeImmutable
    {
        $retentionStart = $now->modify(sprintf(self::RETENTION_MODIFIER, ApiLog::RETENTION_DAYS));
        $from = $this->readDatetime(filters: $filters, variant: ApiParams::FILTER_GTE);
        if (null === $from || $from < $retentionStart) {
            return $retentionStart;
        }

        return $from;
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     */
    private function resolveUntil(array $filters, DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->readDatetime(filters: $filters, variant: ApiParams::FILTER_LTE) ?? $now;
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     */
    private function readDatetime(array $filters, string $variant): ?DateTimeImmutable
    {
        $value = $this->readString(filters: $filters, variant: $variant, field: self::FILTER_DATETIME);
        if (null === $value) {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (DateMalformedStringException) {
            throw $this->createInvalidValueException(variant: $variant, field: self::FILTER_DATETIME);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     */
    private function readString(array $filters, string $variant, string $field): ?string
    {
        if (false === isset($filters[$variant][$field])) {
            return null;
        }
        $value = $filters[$variant][$field];
        if (false === is_string($value)) {
            throw $this->createInvalidValueException(variant: $variant, field: $field);
        }

        return $value;
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     */
    private function readInt(array $filters, string $variant, string $field): ?int
    {
        if (false === isset($filters[$variant][$field])) {
            return null;
        }
        $value = filter_var($filters[$variant][$field], FILTER_VALIDATE_INT);
        if (false === is_int($value)) {
            throw $this->createInvalidValueException(variant: $variant, field: $field);
        }

        return $value;
    }

    /**
     * @template T of BackedEnum
     *
     * @param array<string, array<string, mixed>> $filters
     * @param class-string<T> $enumClass
     *
     * @return T|null
     */
    private function readEnum(array $filters, string $field, string $enumClass): ?BackedEnum
    {
        $value = $this->readString(filters: $filters, variant: ApiParams::FILTER_EQ, field: $field);
        if (null === $value) {
            return null;
        }

        return $enumClass::tryFrom($value)
            ?? throw $this->createInvalidValueException(variant: ApiParams::FILTER_EQ, field: $field);
    }

    /**
     * @param array<string, array<string, mixed>> $filters
     *
     * @return list<string>
     */
    private function readList(array $filters, string $field): array
    {
        $value = $this->readString(filters: $filters, variant: ApiParams::FILTER_IN, field: $field);
        if (null === $value) {
            return [];
        }

        return explode(self::IN_SEPARATOR, $value);
    }

    /**
     * @template T of BackedEnum
     *
     * @param array<string, array<string, mixed>> $filters
     * @param class-string<T> $enumClass
     *
     * @return list<T>
     */
    private function readEnumList(array $filters, string $field, string $enumClass): array
    {
        return array_map(
            fn (string $value): BackedEnum => $enumClass::tryFrom($value)
                ?? throw $this->createInvalidValueException(variant: ApiParams::FILTER_IN, field: $field),
            $this->readList(filters: $filters, field: $field),
        );
    }

    private function createInvalidValueException(string $variant, string $field): BadRequestHttpException
    {
        return new BadRequestHttpException(sprintf(self::ERROR_INVALID_VALUE, sprintf(self::FILTER_NAME_FORMAT, $variant, $field)));
    }
}
