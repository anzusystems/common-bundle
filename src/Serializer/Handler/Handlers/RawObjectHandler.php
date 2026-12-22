<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Serializer\Handler\Handlers;

use AnzuSystems\SerializerBundle\Context\SerializationContext;
use AnzuSystems\SerializerBundle\Handler\Handlers\AbstractHandler;
use AnzuSystems\SerializerBundle\Metadata\Metadata;
use Symfony\Component\TypeInfo\TypeIdentifier;

/**
 * An array with keys reaches JSON as an object; RawArrayHandler passes it the same way but describes it as a list.
 * An empty array would become a JSON list, so it is replaced by an empty object.
 */
final class RawObjectHandler extends AbstractHandler
{
    public function __construct(
        private readonly RawArrayHandler $rawArrayHandler,
    ) {
    }

    /**
     * @return array<array-key, mixed>|object|null
     */
    public function serialize(mixed $value, Metadata $metadata, SerializationContext $context): array|object|null
    {
        $array = $this->rawArrayHandler->serialize(value: $value, metadata: $metadata, context: $context);
        if (is_array($array) && empty($array)) {
            return (object) [];
        }

        return $array;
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
