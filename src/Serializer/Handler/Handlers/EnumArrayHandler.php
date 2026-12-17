<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Serializer\Handler\Handlers;

use AnzuSystems\CommonBundle\Exception\ValidationException;
use AnzuSystems\CommonBundle\Helper\StringHelper;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;
use AnzuSystems\SerializerBundle\Context\SerializationContext;
use AnzuSystems\SerializerBundle\Exception\DeserializationException;
use AnzuSystems\SerializerBundle\Exception\SerializerException;
use AnzuSystems\SerializerBundle\Handler\Handlers\AbstractHandler;
use AnzuSystems\SerializerBundle\Metadata\Metadata;
use BackedEnum;
use Symfony\Component\TypeInfo\TypeIdentifier;
use TypeError;
use ValueError;

final class EnumArrayHandler extends AbstractHandler
{
    private const string QUERY_SEPARATOR = ',';

    /**
     * @return list<int|string>|null
     */
    public function serialize(mixed $value, Metadata $metadata, SerializationContext $context): ?array
    {
        if (null === $value) {
            return null;
        }
        if (false === is_array($value)) {
            throw new SerializerException('Value must be array.');
        }

        return array_map(
            static fn (mixed $enum): int|string => $enum instanceof BackedEnum ? $enum->value : $enum,
            $value,
        ) |> array_values(...);
    }

    /**
     * @return list<EnumInterface>
     */
    public function deserialize(mixed $value, Metadata $metadata): array
    {
        $items = match (true) {
            null === $value => [],
            is_string($value) => $this->splitQueryValue($value),
            is_array($value) => $value,
            default => throw new DeserializationException(ValidationException::ERROR_FIELD_INVALID),
        };
        $enumClass = $this->getEnumClass($metadata);
        $enums = [];
        foreach ($items as $item) {
            try {
                $enums[] = $enumClass::from($item);
            } catch (TypeError|ValueError) {
                throw new DeserializationException(ValidationException::ERROR_FIELD_INVALID);
            }
        }

        return $enums;
    }

    public static function supportsDescribe(string $property, Metadata $metadata): bool
    {
        return is_a(object_or_class: $metadata->customHandler, class: self::class, allow_string: true);
    }

    public function describe(string $property, Metadata $metadata): array
    {
        $describe = parent::describe($property, $metadata);
        $describe['type'] = TypeIdentifier::ARRAY->value;
        $describe['items'] = [
            'type' => TypeIdentifier::STRING->value,
            'enum' => $this->getEnumClass($metadata)::values(),
        ];

        return $describe;
    }

    /**
     * @return class-string<EnumInterface>
     */
    private function getEnumClass(Metadata $metadata): string
    {
        $enumClass = $metadata->customType;
        if (false === is_a(object_or_class: $enumClass, class: EnumInterface::class, allow_string: true)) {
            throw new SerializerException('Target class must be valid EnumInterface.');
        }

        return $enumClass;
    }

    /**
     * @return list<string>
     */
    private function splitQueryValue(string $value): array
    {
        if (StringHelper::isEmpty($value)) {
            return [];
        }

        return explode(self::QUERY_SEPARATOR, $value);
    }
}
