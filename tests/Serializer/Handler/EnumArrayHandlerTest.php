<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Serializer\Handler;

use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Model\DataObject\EnumArrayDto;
use AnzuSystems\CommonBundle\Tests\Data\Model\Enum\DummyEnum;
use AnzuSystems\SerializerBundle\Exception\DeserializationException;
use AnzuSystems\SerializerBundle\Handler\HandlerResolver;
use AnzuSystems\SerializerBundle\Metadata\MetadataRegistry;
use AnzuSystems\SerializerBundle\Serializer;

final class EnumArrayHandlerTest extends AnzuKernelTestCase
{
    private const string PROPERTY = 'states';
    private const string UNKNOWN_VALUE = 'nonsense';

    /**
     * @dataProvider validValueProvider
     *
     * @param list<DummyEnum> $expectedStates
     */
    public function testDeserializesAListOrAQueryValue(mixed $value, array $expectedStates): void
    {
        $dto = $this->getSerializer()->fromArray([self::PROPERTY => $value], EnumArrayDto::class);

        self::assertInstanceOf(EnumArrayDto::class, $dto);
        self::assertSame($expectedStates, $dto->states);
    }

    /**
     * @return array<string, array{mixed, list<DummyEnum>}>
     */
    public static function validValueProvider(): array
    {
        return [
            'list' => [[DummyEnum::StateOne->value, DummyEnum::StateThree->value], [DummyEnum::StateOne, DummyEnum::StateThree]],
            'query value with commas' => [DummyEnum::StateOne->value . ',' . DummyEnum::StateThree->value, [DummyEnum::StateOne, DummyEnum::StateThree]],
            'query value with one value' => [DummyEnum::StateTwo->value, [DummyEnum::StateTwo]],
            'empty query value' => ['', []],
            'empty list' => [[], []],
            'null' => [null, []],
        ];
    }

    public function testMissingValueKeepsTheEmptyList(): void
    {
        $dto = $this->getSerializer()->fromArray([], EnumArrayDto::class);

        self::assertInstanceOf(EnumArrayDto::class, $dto);
        self::assertSame([], $dto->states);
    }

    /**
     * @dataProvider invalidValueProvider
     */
    public function testInvalidValueFailsTheDeserialization(mixed $value): void
    {
        $this->expectException(DeserializationException::class);

        $this->getSerializer()->fromArray([self::PROPERTY => $value], EnumArrayDto::class);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidValueProvider(): array
    {
        return [
            'unknown value in a list' => [[DummyEnum::StateOne->value, self::UNKNOWN_VALUE]],
            'unknown value in a query value' => [DummyEnum::StateOne->value . ',' . self::UNKNOWN_VALUE],
            'trailing comma' => [DummyEnum::StateOne->value . ','],
            'number in a list' => [[5]],
            'null in a list' => [[null]],
            'number' => [5],
        ];
    }

    public function testSerializesTheValues(): void
    {
        $dto = new EnumArrayDto();
        $dto->states = [DummyEnum::StateTwo, DummyEnum::StateOne];

        self::assertSame(
            [self::PROPERTY => [DummyEnum::StateTwo->value, DummyEnum::StateOne->value]],
            $this->getSerializer()->toArray($dto),
        );
    }

    public function testDescribesAnArrayOfTheEnumValues(): void
    {
        $metadata = self::getContainer()->get(MetadataRegistry::class)->get(EnumArrayDto::class)->get(self::PROPERTY);

        $description = self::getContainer()->get(HandlerResolver::class)
            ->getDescriptionHandler(self::PROPERTY, $metadata)
            ->describe(self::PROPERTY, $metadata);

        self::assertSame('array', $description['type']);
        self::assertSame(['type' => 'string', 'enum' => DummyEnum::values()], $description['items']);
    }

    private function getSerializer(): Serializer
    {
        return self::getContainer()->get(Serializer::class);
    }
}
