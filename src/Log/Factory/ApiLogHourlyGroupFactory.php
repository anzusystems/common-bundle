<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Factory;

use AnzuSystems\CommonBundle\Helper\MongoHelper;
use AnzuSystems\CommonBundle\Log\Helper\ApiLogResultHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLogClient;
use AnzuSystems\CommonBundle\Log\Model\ApiLogCredential;
use AnzuSystems\CommonBundle\Log\Model\ApiLogHourlyGroup;
use AnzuSystems\CommonBundle\Log\Model\ApiLogSubject;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogSubjectType;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;

final readonly class ApiLogHourlyGroupFactory
{
    public const string KEY_HOUR = 'hour';
    public const string KEY_CHANNEL = 'channel';
    public const string KEY_SUBJECT_TYPE = 'subjectType';
    public const string KEY_SUBJECT_ID = 'subjectId';
    public const string KEY_CREDENTIAL_TYPE = 'credentialType';
    public const string KEY_CREDENTIAL_ID = 'credentialId';
    public const string KEY_OPERATION = 'operation';

    public const string RESULT_LAST_AT = 'lastAt';
    public const string RESULT_USER_ID = 'userId';
    public const string RESULT_CREDENTIAL_NAME = 'credentialName';
    public const string RESULT_CREDENTIAL_CLIENT_ID = 'credentialClientId';
    public const string RESULT_CLIENT_NAME = 'clientName';
    public const string RESULT_CLIENT_VERSION = 'clientVersion';
    public const string RESULT_TOOL_CALLS = 'toolCalls';
    public const string RESULT_WRITES = 'writes';
    public const string RESULT_CONFIRMATIONS = 'confirmations';
    public const string RESULT_ERRORS = 'errors';
    public const string RESULT_DENIED = 'denied';
    public const string RESULT_LIMITED = 'limited';
    public const string RESULT_AUTH_FAILURES = 'authFailures';
    public const string RESULT_CONNECTION_EVENTS = 'connectionEvents';
    public const string RESULT_DURATION_MS_SUM = 'durationMsSum';
    public const string RESULT_DURATION_MS_MAX = 'durationMsMax';
    public const string RESULT_RESPONSE_BYTES_SUM = 'responseBytesSum';
    public const string RESULT_CONTEXT_IDS = 'contextIds';

    /**
     * @param array<string, mixed> $group
     * @param list<ApiLogValueCount> $failureReasons
     * @param list<ApiLogValueCount> $countries
     * @param list<ApiLogValueCount> $asns
     * @param list<ApiLogValueCount> $userAgents
     * @param list<ApiLogValueCount> $ips
     */
    public function createHourlyGroup(
        array $group,
        array $failureReasons,
        array $countries,
        array $asns,
        array $userAgents,
        array $ips,
        int $distinctIps,
    ): ApiLogHourlyGroup {
        /** @var array<string, mixed> $key */
        $key = $group[MongoHelper::FIELD_ID];
        /** @var list<string> $contextIds */
        $contextIds = $group[self::RESULT_CONTEXT_IDS];

        return new ApiLogHourlyGroup(
            hour: ApiLogResultHelper::createDatetime($key[self::KEY_HOUR]),
            channel: ApiLogChannel::from((string) $key[self::KEY_CHANNEL]),
            subject: $this->createSubject($key),
            credential: $this->createCredential(key: $key, group: $group),
            operation: ApiLogResultHelper::readString($key, self::KEY_OPERATION),
            userId: ApiLogResultHelper::readInt($group, self::RESULT_USER_ID),
            client: $this->createClient($group),
            lastAt: ApiLogResultHelper::createDatetime($group[self::RESULT_LAST_AT]),
            toolCalls: (int) $group[self::RESULT_TOOL_CALLS],
            writes: (int) $group[self::RESULT_WRITES],
            confirmations: (int) $group[self::RESULT_CONFIRMATIONS],
            errors: (int) $group[self::RESULT_ERRORS],
            denied: (int) $group[self::RESULT_DENIED],
            limited: (int) $group[self::RESULT_LIMITED],
            authFailures: (int) $group[self::RESULT_AUTH_FAILURES],
            connectionEvents: (int) $group[self::RESULT_CONNECTION_EVENTS],
            durationMsSum: (int) $group[self::RESULT_DURATION_MS_SUM],
            durationMsMax: (int) $group[self::RESULT_DURATION_MS_MAX],
            responseBytesSum: (int) $group[self::RESULT_RESPONSE_BYTES_SUM],
            failureReasons: $failureReasons,
            contextIds: $this->createContextIds($contextIds),
            distinctIps: $distinctIps,
            ips: $ips,
            countries: $countries,
            asns: $asns,
            userAgents: $userAgents,
        );
    }

    /**
     * @param array<string, mixed> $key
     */
    private function createSubject(array $key): ?ApiLogSubject
    {
        $subjectType = ApiLogResultHelper::readString($key, self::KEY_SUBJECT_TYPE);
        $subjectId = ApiLogResultHelper::readInt($key, self::KEY_SUBJECT_ID);
        if (null === $subjectType || null === $subjectId) {
            return null;
        }

        return new ApiLogSubject(type: ApiLogSubjectType::from($subjectType), id: $subjectId);
    }

    /**
     * @param array<string, mixed> $key
     * @param array<string, mixed> $group
     */
    private function createCredential(array $key, array $group): ?ApiLogCredential
    {
        $credentialType = ApiLogResultHelper::readString($key, self::KEY_CREDENTIAL_TYPE);
        $credentialId = ApiLogResultHelper::readInt($key, self::KEY_CREDENTIAL_ID);
        if (null === $credentialType || null === $credentialId) {
            return null;
        }

        return new ApiLogCredential(
            type: McpAuthMethod::from($credentialType),
            id: $credentialId,
            name: (string) ApiLogResultHelper::readString($group, self::RESULT_CREDENTIAL_NAME),
            clientId: ApiLogResultHelper::readString($group, self::RESULT_CREDENTIAL_CLIENT_ID),
        );
    }

    /**
     * @param array<string, mixed> $group
     */
    private function createClient(array $group): ?ApiLogClient
    {
        $clientName = ApiLogResultHelper::readString($group, self::RESULT_CLIENT_NAME);
        if (null === $clientName) {
            return null;
        }

        return ApiLogClient::create(name: $clientName, version: ApiLogResultHelper::readString($group, self::RESULT_CLIENT_VERSION));
    }

    /**
     * @param list<string> $contextIds newest first
     *
     * @return list<string>
     */
    private function createContextIds(array $contextIds): array
    {
        return array_unique($contextIds) |> array_values(...);
    }
}
