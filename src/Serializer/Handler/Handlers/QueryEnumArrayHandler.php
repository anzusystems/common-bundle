<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Serializer\Handler\Handlers;

use AnzuSystems\CommonBundle\Helper\StringHelper;
use AnzuSystems\Contracts\Model\Enum\EnumInterface;
use AnzuSystems\SerializerBundle\Context\SerializationContext;
use AnzuSystems\SerializerBundle\Handler\Handlers\AbstractHandler;
use AnzuSystems\SerializerBundle\Metadata\Metadata;

/**
 * Only for a filter read from the query: in a JSON body an empty text would silently become an empty list.
 */
final class QueryEnumArrayHandler extends AbstractHandler
{
    private const string SEPARATOR = ',';

    public function __construct(
        private readonly EnumArrayHandler $enumArrayHandler,
    ) {
    }

    /**
     * @return list<int|string>|null
     */
    public function serialize(mixed $value, Metadata $metadata, SerializationContext $context): ?array
    {
        return $this->enumArrayHandler->serialize(value: $value, metadata: $metadata, context: $context);
    }

    /**
     * @return list<EnumInterface>
     */
    public function deserialize(mixed $value, Metadata $metadata): array
    {
        return $this->enumArrayHandler->deserialize(is_string($value) ? $this->split($value) : $value, $metadata);
    }

    public static function supportsDescribe(string $property, Metadata $metadata): bool
    {
        return is_a(object_or_class: $metadata->customHandler, class: self::class, allow_string: true);
    }

    public function describe(string $property, Metadata $metadata): array
    {
        return $this->enumArrayHandler->describe($property, $metadata);
    }

    /**
     * @return list<string>
     */
    private function split(string $value): array
    {
        return StringHelper::isEmpty($value) ? [] : explode(self::SEPARATOR, $value);
    }
}
