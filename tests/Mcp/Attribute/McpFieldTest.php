<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Mcp\Attribute;

use AnzuSystems\CommonBundle\Mcp\Attribute\McpField;
use LogicException;
use PHPUnit\Framework\TestCase;

final class McpFieldTest extends TestCase
{
    /**
     * @dataProvider mismatchedValuesProvider
     *
     * @param array<string, int|float|string> $values
     */
    public function testRejectsMismatchedValues(string $description, array $values, string $expectedMessage): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($expectedMessage);

        McpField::fillPlaceholders($description, $values);
    }

    /**
     * @return iterable<string, array{string, array<string, int|float|string>, string}>
     */
    public static function mismatchedValuesProvider(): iterable
    {
        yield 'placeholder without value' => ['Call {{ tool }}.', [], 'Placeholders "tool" have no value'];
        yield 'value without placeholder' => ['Call it.', ['tool' => 'x'], 'Values "tool" have no placeholder'];
    }
}
