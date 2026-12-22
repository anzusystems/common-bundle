<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Factory;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Mcp\Factory\McpSchemaFactory;
use AnzuSystems\CommonBundle\Mcp\Model\Decorator\McpToolCallLogDecorator;
use AnzuSystems\CommonBundle\Mcp\Model\McpPageWindow;
use AnzuSystems\CommonBundle\Mcp\Model\Response\McpLogsByContextResponse;
use AnzuSystems\CommonBundle\Serializer\Handler\Handlers\McpDateTimeHandler;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\ArrayExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\BareArrayExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\ChildExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\CollectionExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\CompoundExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\ConstraintExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\DateExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\HookedExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\McpDateExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\PageExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\PreviewHashExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\PromotedExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\UntypedCollectionExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\UuidExampleRequest;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Response\SerializedNameChildExampleResponse;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Validator\Constraints\ExampleIdFilter;
use AnzuSystems\CommonBundle\Tests\Mcp\McpSerializerFactory;
use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;

final class McpSchemaFactoryTest extends TestCase
{
    private const array UUID_SCHEMA = [
        'type' => 'string',
        'format' => 'uuid',
    ];
    private const array HOOKED_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'query' => [
                'type' => 'string',
                'maxLength' => HookedExampleRequest::QUERY_MAX_LENGTH,
                'default' => '',
            ],
        ],
        'additionalProperties' => false,
    ];
    private const string REQUIRED = 'required';
    private const array LOGS_BY_CONTEXT_FIELDS = ['auditLogs', 'appLogs', 'mcpToolCalls'];

    public function testPreviewHashIsLeftToTheValidator(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(PreviewHashExampleRequest::class);

        self::assertArrayHasKey('previewHash', $schema[McpSchemaFactory::PROPERTIES]);
        self::assertArrayNotHasKey(self::REQUIRED, $schema);
    }

    public function testCompoundConstraintDescribesThePropertyLikeItsConstraints(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(CompoundExampleRequest::class);

        self::assertSame(ExampleIdFilter::MAX, $schema[McpSchemaFactory::PROPERTIES]['ids']['maxItems']);
    }

    public function testUuidPropertyIsAStringOfUuidFormat(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(UuidExampleRequest::class);

        self::assertSame(self::UUID_SCHEMA, $schema[McpSchemaFactory::PROPERTIES]['docId']);
    }

    /**
     * @dataProvider collectionPropertyProvider
     *
     * @param array<string, mixed> $expectedSchema
     */
    public function testCollectionPropertyIsDescribedLikeAList(string $property, array $expectedSchema): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(CollectionExampleRequest::class);

        self::assertSame($expectedSchema, $schema[McpSchemaFactory::PROPERTIES][$property]);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function collectionPropertyProvider(): array
    {
        return [
            'Collection<int, X>' => ['items', [
                'type' => 'array',
                'items' => self::HOOKED_SCHEMA,
                'minItems' => 1,
                'maxItems' => CollectionExampleRequest::ITEMS_MAX,
            ]],
            'Collection<string, X>' => ['itemsByKey', [
                'type' => 'object',
                'additionalProperties' => self::HOOKED_SCHEMA,
            ]],
        ];
    }

    public function testUntypedCollectionFailsWithItsMemberName(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf(McpSchemaFactory::UNTYPED_COLLECTION_MESSAGE, UntypedCollectionExampleRequest::class, 'items'));

        new McpSchemaFactory()
            ->createForClass(UntypedCollectionExampleRequest::class);
    }

    /**
     * @dataProvider arrayPropertyProvider
     *
     * @param array<string, mixed> $expectedSchema
     */
    public function testArrayIsAnObjectOnlyWithAStringKey(string $property, array $expectedSchema): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(ArrayExampleRequest::class);

        self::assertSame($expectedSchema, $schema[McpSchemaFactory::PROPERTIES][$property]);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function arrayPropertyProvider(): array
    {
        $stringList = ['type' => 'array', 'items' => ['type' => 'string'], 'default' => []];

        return [
            'list<X>' => ['listOfStrings', $stringList],
            'array<int, X>' => ['stringsByInt', $stringList],
            'array<array-key, X>' => ['stringsByArrayKey', $stringList],
            'array<mixed> has no item schema' => ['arrayOfMixed', ['type' => 'array', 'default' => []]],
            'array<string, mixed>' => ['mixedByString', ['type' => 'object', 'additionalProperties' => true, 'default' => []]],
            'array<int, X> kept by RawArrayHandler' => ['rawStringsByInt', ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'default' => []]],
            'nullable array<int, X> kept by RawArrayHandler' => [
                'nullableRawStringsByInt',
                ['type' => ['null', 'object'], 'additionalProperties' => ['type' => 'string'], 'default' => null],
            ],
            'list<X> kept by RawArrayHandler' => ['rawListOfStrings', $stringList],
        ];
    }

    public function testParamsOfAToolCallLogStayAnObject(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(McpToolCallLogDecorator::class);

        $params = $schema[McpSchemaFactory::PROPERTIES]['params'];
        self::assertStringContainsString(ApiLog::PARAMS_TRUNCATED_KEY, $params[McpSchemaFactory::DESCRIPTION]);
        unset($params[McpSchemaFactory::DESCRIPTION]);
        self::assertSame(['type' => 'object', 'additionalProperties' => true], $params);
    }

    public function testUntypedArrayFailsWithItsMemberName(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf(McpSchemaFactory::UNTYPED_ARRAY_MESSAGE, BareArrayExampleRequest::class, 'items'));

        new McpSchemaFactory()
            ->createForClass(BareArrayExampleRequest::class);
    }

    /**
     * @dataProvider mcpDatePropertyProvider
     *
     * @param array<string, mixed> $expectedSchema
     */
    public function testMcpDatePropertyIsAStringDescribingItsFormat(string $property, array $expectedSchema): void
    {
        $factory = new McpSchemaFactory();
        $schema = $factory->createForClass(McpDateExampleRequest::class);

        self::assertSame($expectedSchema, $schema[McpSchemaFactory::PROPERTIES][$property]);
        self::assertSame(['at'], $schema[self::REQUIRED]);
        self::assertContains(McpDateTimeHandler::class, $factory->getDescribedClasses());
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function mcpDatePropertyProvider(): array
    {
        return [
            'end of a period' => ['until', [
                'type' => ['null', 'string'],
                'description' => McpDateExampleRequest::UNTIL_DESCRIPTION . ' ' . McpDateTimeHandler::FORMAT_DESCRIPTION . ' ' . McpDateTimeHandler::END_OF_DAY_DESCRIPTION,
                'default' => null,
            ]],
            'DateTimeImmutable' => ['at', [
                'type' => 'string',
                'description' => McpDateTimeHandler::FORMAT_DESCRIPTION,
            ]],
        ];
    }

    public function testClassWithoutSerializeMembersFailsWithItsName(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(sprintf(McpSchemaFactory::UNDESCRIBED_CLASS_MESSAGE, DateTimeImmutable::class));

        new McpSchemaFactory()
            ->createForClass(DateExampleRequest::class);
    }

    public function testPrivatePropertiesOfAParentAreDescribedAndTheChildWins(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(ChildExampleRequest::class);

        self::assertSame(['own', 'shared', 'parentOnly'], array_keys($schema[McpSchemaFactory::PROPERTIES]));
        self::assertSame('child', $schema[McpSchemaFactory::PROPERTIES]['shared']['default']);
        self::assertSame('parent', $schema[McpSchemaFactory::PROPERTIES]['parentOnly']['default']);
    }

    public function testSchemaHasTheKeysTheSerializerWrites(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(SerializedNameChildExampleResponse::class);
        $serialized = McpSerializerFactory::create()
            ->toArray(new SerializedNameChildExampleResponse());

        self::assertSame(array_keys($serialized), array_keys($schema[McpSchemaFactory::PROPERTIES]));
        self::assertSame(
            ['title', 'renamed', 'inherited', 'active', 'label', 'issue', 'getÉtat'],
            array_keys($schema[McpSchemaFactory::PROPERTIES]),
        );
        self::assertSame('string', $schema[McpSchemaFactory::PROPERTIES]['title'][McpSchemaFactory::TYPE]);
        self::assertSame('child', $serialized['title']);
    }

    /**
     * @dataProvider constraintProvider
     *
     * @param array<string, mixed> $expectedSchema
     */
    public function testConstraintBecomesItsSchemaKeyword(string $property, array $expectedSchema): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(ConstraintExampleRequest::class);

        self::assertSame($expectedSchema, $schema[McpSchemaFactory::PROPERTIES][$property]);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function constraintProvider(): array
    {
        return [
            'All' => ['all', [
                'type' => 'array',
                'items' => ['type' => 'string', 'maxLength' => 5, 'minLength' => 1],
                'default' => [],
            ]],
            'Range' => ['range', ['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'default' => 1]],
            'GreaterThan on an integer is the next inclusive bound' => ['greaterThanInteger', ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
            'GreaterThan on a number stays exclusive' => ['greaterThanNumber', ['type' => 'number', 'exclusiveMinimum' => 0, 'default' => 1.0]],
            'GreaterThanOrEqual' => ['greaterThanOrEqual', ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
            'LessThan on an integer is the previous inclusive bound' => ['lessThanInteger', ['type' => 'integer', 'maximum' => 9, 'default' => 1]],
            'LessThanOrEqual' => ['lessThanOrEqual', ['type' => 'integer', 'maximum' => 10, 'default' => 1]],
            'Choice' => ['choice', ['type' => 'string', 'enum' => ['first', 'second'], 'default' => 'first']],
            'Choice on a nullable property keeps null' => ['nullableChoice', ['type' => ['null', 'string'], 'enum' => ['first', 'second', null], 'default' => null]],
            'Choice with multiple limits each item' => ['multipleChoice', ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['first', 'second']], 'default' => []]],
            'Choice with match false is left to the validator' => ['notMatchingChoice', ['type' => 'string', 'default' => 'third']],
        ];
    }

    /**
     * @dataProvider requiredConstraintProvider
     */
    public function testConstraintMakesAPropertyWithADefaultRequired(string $property, bool $expectedRequired): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(ConstraintExampleRequest::class);

        self::assertSame($expectedRequired, in_array(needle: $property, haystack: $schema[self::REQUIRED] ?? [], strict: true));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function requiredConstraintProvider(): array
    {
        return [
            'NotBlank' => ['notBlank', true],
            'NotBlank allowing null' => ['notBlankAllowingNull', false],
            'NotNull' => ['notNull', true],
            'Count with a minimum' => ['countMin', true],
            'no constraint that requires a value' => ['range', false],
        ];
    }

    public function testPageOfAPageRequestIsLimitedToThePageWindow(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(PageExampleRequest::class);

        self::assertSame(
            [
                'type' => 'integer',
                'minimum' => McpPageWindow::PAGE_MIN,
                'maximum' => McpPageWindow::PAGE_MAX,
                'description' => PageExampleRequest::PAGE_DESCRIPTION,
                'default' => McpPageWindow::PAGE_MIN,
            ],
            $schema[McpSchemaFactory::PROPERTIES]['page'],
        );
        self::assertArrayNotHasKey(self::REQUIRED, $schema);
    }

    public function testPromotedPropertyTakesTheDefaultOfItsConstructorParameter(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(PromotedExampleRequest::class);

        self::assertSame(['type' => 'integer', 'default' => PromotedExampleRequest::LIMIT_DEFAULT], $schema[McpSchemaFactory::PROPERTIES]['limit']);
        self::assertSame(['query'], $schema[self::REQUIRED]);
    }

    public function testVirtualOutputPropertiesAreRequiredInDeclarationOrder(): void
    {
        $schema = new McpSchemaFactory()
            ->createForClass(McpLogsByContextResponse::class);

        self::assertSame(self::LOGS_BY_CONTEXT_FIELDS, $schema[self::REQUIRED]);
        self::assertSame(self::LOGS_BY_CONTEXT_FIELDS, array_keys($schema[McpSchemaFactory::PROPERTIES]));
    }
}
