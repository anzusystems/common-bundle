<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Factory;

use AnzuSystems\CommonBundle\Mcp\Factory\McpOutputDescriptionFactory;
use AnzuSystems\CommonBundle\Tests\Data\Mcp\Model\Response\DescribedExampleResponse;
use PHPUnit\Framework\TestCase;

final class McpOutputDescriptionFactoryTest extends TestCase
{
    public function testPlainFieldsShareTheFirstLineAndADescribedObjectListsItsFieldsInline(): void
    {
        self::assertSame(
            implode(PHP_EOL, [
                'Returns:',
                '- id, name',
                '- count: Described plain field. Its second sentence.',
                '- item (query): Described object of plain fields.',
            ]),
            new McpOutputDescriptionFactory()
                ->createForClass(DescribedExampleResponse::class),
        );
    }
}
