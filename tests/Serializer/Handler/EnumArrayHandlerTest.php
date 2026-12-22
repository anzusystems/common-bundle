<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Serializer\Handler;

use AnzuSystems\CommonBundle\Tests\AnzuKernelTestCase;
use AnzuSystems\CommonBundle\Tests\Data\Model\DataObject\EnumArrayDto;
use AnzuSystems\CommonBundle\Tests\Data\Model\Enum\DummyEnum;
use AnzuSystems\SerializerBundle\Exception\DeserializationException;
use AnzuSystems\SerializerBundle\Serializer;

final class EnumArrayHandlerTest extends AnzuKernelTestCase
{
    private const string PROPERTY = 'states';
    private const string QUERY_PROPERTY = 'queryStates';
    private const string UNKNOWN_VALUE = 'nonsense';

    /**
     * @dataProvider validValueProvider
     *
     * @param list<DummyEnum> $expectedStates
     */
    public function testDeserializesAList(mixed $value, array $expectedStates): void
    {
        $dto = $this->getSerializer()->fromArray([
            self::PROPERTY => $value,
            self::QUERY_PROPERTY => $value,
        ], EnumArrayDto::class);

        self::assertInstanceOf(EnumArrayDto::class, $dto);
        self::assertSame($expectedStates, $dto->states);
        self::assertSame($expectedStates, $dto->queryStates);
    }

    /**
     * @return array<string, array{mixed, list<DummyEnum>}>
     */
    public static function validValueProvider(): array
    {
        return [
            'list' => [[DummyEnum::StateOne->value, DummyEnum::StateThree->value], [DummyEnum::StateOne, DummyEnum::StateThree]],
            'null' => [null, []],
        ];
    }

    /**
     * @dataProvider textProvider
     *
     * @param list<DummyEnum> $expectedStates
     */
    public function testTextIsReadOnlyFromTheQuery(string $value, array $expectedStates): void
    {
        $dto = $this->getSerializer()->fromArray([self::QUERY_PROPERTY => $value], EnumArrayDto::class);

        self::assertInstanceOf(EnumArrayDto::class, $dto);
        self::assertSame($expectedStates, $dto->queryStates);

        $this->expectException(DeserializationException::class);

        $this->getSerializer()->fromArray([self::PROPERTY => $value], EnumArrayDto::class);
    }

    /**
     * @return array<string, array{string, list<DummyEnum>}>
     */
    public static function textProvider(): array
    {
        return [
            'values with commas' => [DummyEnum::StateOne->value . ',' . DummyEnum::StateThree->value, [DummyEnum::StateOne, DummyEnum::StateThree]],
            'empty text' => ['', []],
        ];
    }

    /**
     * @dataProvider invalidValueProvider
     */
    public function testInvalidValueFailsTheDeserialization(string $property, mixed $value): void
    {
        $this->expectException(DeserializationException::class);

        $this->getSerializer()->fromArray([$property => $value], EnumArrayDto::class);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidValueProvider(): iterable
    {
        foreach ([self::PROPERTY, self::QUERY_PROPERTY] as $property) {
            yield $property . ': unknown value in a list' => [$property, [DummyEnum::StateOne->value, self::UNKNOWN_VALUE]];
        }
    }

    public function testSerializesTheValues(): void
    {
        $dto = new EnumArrayDto();
        $dto->states = [DummyEnum::StateTwo, DummyEnum::StateOne];
        $dto->queryStates = [DummyEnum::StateThree];

        self::assertSame(
            [
                self::PROPERTY => [DummyEnum::StateTwo->value, DummyEnum::StateOne->value],
                self::QUERY_PROPERTY => [DummyEnum::StateThree->value],
            ],
            $this->getSerializer()->toArray($dto),
        );
    }

    private function getSerializer(): Serializer
    {
        return self::getContainer()->get(Serializer::class);
    }
}
