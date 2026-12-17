<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Serializer\Handler\Handlers;

use AnzuSystems\SerializerBundle\Context\SerializationContext;
use AnzuSystems\SerializerBundle\Handler\Handlers\AbstractHandler;
use AnzuSystems\SerializerBundle\Metadata\Metadata;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * An array with keys reaches JSON as an object; RawArrayHandler passes it the same way but describes it as a list.
 */
final class RawObjectHandler extends AbstractHandler
{
    public function __construct(
        private readonly RawArrayHandler $rawArrayHandler,
    ) {
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function serialize(mixed $value, Metadata $metadata, SerializationContext $context): ?array
    {
        return $this->rawArrayHandler->serialize(value: $value, metadata: $metadata, context: $context);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function deserialize(mixed $value, Metadata $metadata): array
    {
        return $this->rawArrayHandler->deserialize($value, $metadata);
    }

    public function describe(string $property, Metadata $metadata): array
    {
        $description = parent::describe($property, $metadata);
        $description['type'] = TypeIdentifier::OBJECT->value;
        unset($description['items']);

        return $description;
    }
}
