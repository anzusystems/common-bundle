<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Serializer\Handler;

use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Request\ArrayExampleRequest;
use AnzuSystems\SerializerBundle\Handler\HandlerResolver;
use AnzuSystems\SerializerBundle\Metadata\MetadataRegistry;
use AnzuSystems\SerializerBundle\Serializer;
use DateTimeImmutable;

final class RawObjectHandlerTest extends AnzuKernelTestCase
{
    /**
     * @dataProvider describeProvider
     *
     * @param class-string $className
     */
    public function testDescribesAMapAsAnObjectAndAListAsAnArray(string $className, string $property, string $expectedType, bool $expectedItems): void
    {
        $metadata = self::getContainer()->get(MetadataRegistry::class)->get($className)->get($property);

        $description = self::getContainer()->get(HandlerResolver::class)
            ->getDescriptionHandler($property, $metadata)
            ->describe($property, $metadata);

        self::assertSame($expectedType, $description['type']);
        self::assertSame($expectedItems, array_key_exists('items', $description));
    }

    public static function describeProvider(): array
    {
        return [
            'params of the API log' => [ApiLog::class, 'params', 'object', false],
            'list kept by RawArrayHandler' => [ArrayExampleRequest::class, 'rawListOfStrings', 'array', true],
        ];
    }

    /**
     * @dataProvider serializeProvider
     *
     * @param array<string, mixed>|null $params
     */
    public function testSerializesTheArrayAsAnObject(?array $params, string $expectedJson): void
    {
        $apiLog = new ApiLog(
            id: '0123456789abcdef01234567',
            datetime: new DateTimeImmutable(),
            channel: ApiLogChannel::Mcp,
            event: ApiLogEvent::ToolCall,
            outcome: ApiLogOutcome::Ok,
            contextId: 'context',
        );
        $apiLog->params = $params;

        $json = self::getContainer()->get(Serializer::class)->serialize($apiLog);
        self::assertSame($expectedJson, json_encode(json_decode($json, flags: JSON_THROW_ON_ERROR)->params, JSON_THROW_ON_ERROR));
    }

    public static function serializeProvider(): array
    {
        return [
            'map with a nested list' => [['query' => 'text', 'ids' => [3, 1], 'filter' => ['siteId' => 2]], '{"query":"text","ids":[3,1],"filter":{"siteId":2}}'],
            'map with a nested empty list' => [['ids' => []], '{"ids":[]}'],
            'empty' => [[], '{}'],
            'null' => [null, 'null'],
        ];
    }
}
