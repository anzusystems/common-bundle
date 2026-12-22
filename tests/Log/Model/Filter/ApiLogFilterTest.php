<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Log\Model\Filter;

use AnzuSystems\CommonBundle\Exception\ValidationException;
use AnzuSystems\CommonBundle\Log\Finder\ApiLogFinder;
use AnzuSystems\CommonBundle\Log\Model\Filter\AbstractApiLogCallFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogAuthFailureFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogCallFilter;
use AnzuSystems\CommonBundle\Log\Model\Filter\ApiLogMyCallFilter;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\SerializerBundle\Exception\DeserializationException;
use AnzuSystems\SerializerBundle\Serializer;
use DateTimeImmutable;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ApiLogFilterTest extends AnzuKernelTestCase
{
    private const string FROM = '2026-12-01T10:00:00.000000Z';
    private const string TO = '2026-12-02T10:00:00.000000Z';
    private const string TOOL_A = 'tool_a';
    private const string TOKEN_A = 'Token A';
    private const string IP = '10.0.0.1';
    private const string CONTEXT_A = 'context-a';
    private const string CONTEXT_B = 'context-b';
    private const string UNKNOWN_TOKEN = 'unknownToken';
    private const string REVOKED_TOKEN = 'revokedToken';
    private const string UNKNOWN_VALUE = 'nonsense';

    /**
     * @dataProvider callFilterClassProvider
     *
     * @param class-string<AbstractApiLogCallFilter> $filterClass
     */
    public function testCallFilterWithoutParametersHasTheDefaults(string $filterClass): void
    {
        $filter = $this->deserialize(query: [], filterClass: $filterClass);

        self::assertSame(ApiLogChannel::Mcp, $filter->channel);
        self::assertNull($filter->from);
        self::assertNull($filter->to);
        self::assertNull($filter->credentialType);
        self::assertNull($filter->credentialId);
        self::assertNull($filter->credentialName);
        self::assertNull($filter->operation);
        self::assertNull($filter->ip);
        self::assertSame([], $filter->outcomes);
        self::assertSame([], $filter->events);
        self::assertSame([], $filter->contextIds);
        self::assertSame(ApiLogFinder::LIMIT_DEFAULT, $filter->limit);
        self::assertSame(0, $filter->offset);
        self::assertCount(0, $this->getValidator()->validate($filter));
    }

    /**
     * @return array<string, array{class-string<AbstractApiLogCallFilter>}>
     */
    public static function callFilterClassProvider(): array
    {
        return [
            'calls' => [ApiLogCallFilter::class],
            'calls of the user' => [ApiLogMyCallFilter::class],
        ];
    }

    public function testCallFilterReadsTheQuery(): void
    {
        $filter = $this->deserialize(
            query: [
                'channel' => ApiLogChannel::Mcp->value,
                'from' => self::FROM,
                'to' => self::TO,
                'userId' => '3',
                'credentialType' => McpAuthMethod::PersonalAccessToken->value,
                'credentialId' => '20',
                'credentialName' => self::TOKEN_A,
                'operation' => self::TOOL_A,
                'ip' => self::IP,
                'outcomes' => implode(',', [ApiLogOutcome::Ok->value, ApiLogOutcome::Error->value]),
                'events' => ApiLogEvent::ToolCall->value,
                'contextIds' => implode(',', [self::CONTEXT_A, self::CONTEXT_B]),
                'limit' => '5',
                'offset' => '10',
            ],
            filterClass: ApiLogCallFilter::class,
        );

        self::assertInstanceOf(ApiLogCallFilter::class, $filter);
        self::assertEquals(new DateTimeImmutable(self::FROM), $filter->from);
        self::assertEquals(new DateTimeImmutable(self::TO), $filter->to);
        self::assertSame(3, $filter->userId);
        self::assertSame(McpAuthMethod::PersonalAccessToken, $filter->credentialType);
        self::assertSame(20, $filter->credentialId);
        self::assertSame(self::TOKEN_A, $filter->credentialName);
        self::assertSame(self::TOOL_A, $filter->operation);
        self::assertSame(self::IP, $filter->ip);
        self::assertSame([ApiLogOutcome::Ok, ApiLogOutcome::Error], $filter->outcomes);
        self::assertSame([ApiLogEvent::ToolCall], $filter->events);
        self::assertSame([self::CONTEXT_A, self::CONTEXT_B], $filter->contextIds);
        self::assertSame(5, $filter->limit);
        self::assertSame(10, $filter->offset);
    }

    public function testUnknownParametersAreIgnored(): void
    {
        $filter = $this->deserialize(
            query: [
                'userId' => '3',
                'order' => ['_id' => 'asc'],
                'filter_eq' => ['operation' => self::TOOL_A],
            ],
            filterClass: ApiLogMyCallFilter::class,
        );

        self::assertNull($filter->operation);
        self::assertCount(0, $this->getValidator()->validate($filter));
    }

    /**
     * @dataProvider invalidQueryValueProvider
     *
     * @param class-string<AbstractApiLogCallFilter|ApiLogAuthFailureFilter> $filterClass
     * @param array<string, string> $query
     */
    public function testInvalidQueryValueFailsTheDeserialization(string $filterClass, array $query): void
    {
        $this->expectException(DeserializationException::class);

        $this->deserialize(query: $query, filterClass: $filterClass);
    }

    /**
     * @return array<string, array{class-string<AbstractApiLogCallFilter|ApiLogAuthFailureFilter>, array<string, string>}>
     */
    public static function invalidQueryValueProvider(): array
    {
        return [
            'unknown outcome' => [ApiLogCallFilter::class, ['outcomes' => ApiLogOutcome::Ok->value . ',' . self::UNKNOWN_VALUE]],
            'unknown event' => [ApiLogMyCallFilter::class, ['events' => self::UNKNOWN_VALUE]],
            'unknown channel' => [ApiLogAuthFailureFilter::class, ['channel' => self::UNKNOWN_VALUE]],
            'unknown credential type' => [ApiLogCallFilter::class, ['credentialType' => 'oauthGrant']],
            'invalid date' => [ApiLogCallFilter::class, ['from' => 'yesterday-ish']],
            'invalid limit' => [ApiLogAuthFailureFilter::class, ['limit' => 'many']],
        ];
    }

    /**
     * @dataProvider validationProvider
     *
     * @param class-string<AbstractApiLogCallFilter|ApiLogAuthFailureFilter> $filterClass
     * @param array<string, string> $query
     * @param array<string, string> $expectedViolations
     */
    public function testValidation(string $filterClass, array $query, array $expectedViolations): void
    {
        $violations = $this->getValidator()->validate($this->deserialize(query: $query, filterClass: $filterClass));

        $actualViolations = [];
        foreach ($violations as $violation) {
            $actualViolations[$violation->getPropertyPath()] = (string) $violation->getMessage();
        }
        self::assertSame($expectedViolations, $actualViolations);
    }

    /**
     * @return array<string, array{class-string<AbstractApiLogCallFilter|ApiLogAuthFailureFilter>, array<string, string>, array<string, string>}>
     */
    public static function validationProvider(): array
    {
        return [
            'lowest limit' => [ApiLogCallFilter::class, ['limit' => (string) ApiLogFinder::LIMIT_MIN], []],
            'highest limit' => [ApiLogMyCallFilter::class, ['limit' => (string) ApiLogFinder::LIMIT_MAX], []],
            'limit below the lowest' => [ApiLogCallFilter::class, ['limit' => (string) (ApiLogFinder::LIMIT_MIN - 1)], ['limit' => ValidationException::ERROR_FIELD_INVALID]],
            'limit above the highest' => [ApiLogMyCallFilter::class, ['limit' => (string) (ApiLogFinder::LIMIT_MAX + 1)], ['limit' => ValidationException::ERROR_FIELD_INVALID]],
            'offset 0' => [ApiLogCallFilter::class, ['offset' => '0'], []],
            'negative offset' => [ApiLogCallFilter::class, ['offset' => '-1'], ['offset' => ValidationException::ERROR_FIELD_RANGE_MIN]],
            'most context ids' => [ApiLogCallFilter::class, ['contextIds' => self::createContextIds(AbstractApiLogCallFilter::CONTEXT_IDS_MAX)], []],
            'too many context ids' => [
                ApiLogMyCallFilter::class,
                ['contextIds' => self::createContextIds(AbstractApiLogCallFilter::CONTEXT_IDS_MAX + 1)],
                ['contextIds' => ValidationException::ERROR_FIELD_RANGE_MAX],
            ],
            'auth failures without parameters' => [ApiLogAuthFailureFilter::class, [], []],
            'auth failures limit above the highest' => [ApiLogAuthFailureFilter::class, ['limit' => (string) (ApiLogFinder::LIMIT_MAX + 1)], ['limit' => ValidationException::ERROR_FIELD_INVALID]],
            'auth failures negative offset' => [ApiLogAuthFailureFilter::class, ['offset' => '-1'], ['offset' => ValidationException::ERROR_FIELD_RANGE_MIN]],
        ];
    }

    public function testAuthFailureFilterReadsTheQueryAndHasTheDefaults(): void
    {
        $defaults = $this->deserialize(query: [], filterClass: ApiLogAuthFailureFilter::class);

        self::assertSame(ApiLogChannel::Mcp, $defaults->channel);
        self::assertNull($defaults->from);
        self::assertNull($defaults->to);
        self::assertSame([], $defaults->failureReasons);
        self::assertSame(ApiLogFinder::LIMIT_DEFAULT, $defaults->limit);
        self::assertSame(0, $defaults->offset);

        $filter = $this->deserialize(
            query: [
                'from' => self::FROM,
                'to' => self::TO,
                'failureReasons' => implode(',', [self::UNKNOWN_TOKEN, self::REVOKED_TOKEN]),
                'limit' => '50',
                'offset' => '20',
            ],
            filterClass: ApiLogAuthFailureFilter::class,
        );

        self::assertEquals(new DateTimeImmutable(self::FROM), $filter->from);
        self::assertEquals(new DateTimeImmutable(self::TO), $filter->to);
        self::assertSame([self::UNKNOWN_TOKEN, self::REVOKED_TOKEN], $filter->failureReasons);
        self::assertSame(50, $filter->limit);
        self::assertSame(20, $filter->offset);
    }

    /**
     * @template T of object
     *
     * @param array<string, mixed> $query
     * @param class-string<T> $filterClass
     *
     * @return T
     */
    private function deserialize(array $query, string $filterClass): object
    {
        $filter = self::getContainer()->get(Serializer::class)->fromArray($query, $filterClass);
        self::assertInstanceOf($filterClass, $filter);

        return $filter;
    }

    private function getValidator(): ValidatorInterface
    {
        return self::getContainer()->get(ValidatorInterface::class);
    }

    private static function createContextIds(int $count): string
    {
        return implode(',', array_map(static fn (int $index): string => sprintf('context-%d', $index), range(1, $count)));
    }
}
