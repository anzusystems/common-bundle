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
use AnzuSystems\SerializerBundle\Serializer;
use DateTimeImmutable;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ApiLogFilterTest extends AnzuKernelTestCase
{
    private const string PARAM_LIMIT = 'limit';
    private const string PARAM_OFFSET = 'offset';
    private const string PARAM_CONTEXT_IDS = 'contextIds';
    private const string FROM = '2026-12-01T10:00:00.000000Z';
    private const string TO = '2026-12-02T10:00:00.000000Z';
    private const string TOOL_A = 'tool_a';
    private const string TOKEN_A = 'Token A';
    private const string IP = '10.0.0.1';
    private const string CONTEXT_A = 'context-a';
    private const string CONTEXT_B = 'context-b';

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
                self::PARAM_CONTEXT_IDS => implode(',', [self::CONTEXT_A, self::CONTEXT_B]),
                self::PARAM_LIMIT => '5',
                self::PARAM_OFFSET => '10',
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
            'limit above the highest' => [ApiLogMyCallFilter::class, [self::PARAM_LIMIT => (string) (ApiLogFinder::LIMIT_MAX + 1)], [self::PARAM_LIMIT => ValidationException::ERROR_FIELD_INVALID]],
            'negative offset' => [ApiLogCallFilter::class, [self::PARAM_OFFSET => '-1'], [self::PARAM_OFFSET => ValidationException::ERROR_FIELD_RANGE_MIN]],
            'too many context ids' => [
                ApiLogMyCallFilter::class,
                [self::PARAM_CONTEXT_IDS => self::createContextIds(AbstractApiLogCallFilter::CONTEXT_IDS_MAX + 1)],
                [self::PARAM_CONTEXT_IDS => ValidationException::ERROR_FIELD_RANGE_MAX],
            ],
        ];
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
