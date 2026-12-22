<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Tests\Data\Model\DataObject;

use AnzuSystems\CommonBundle\Serializer\Handler\Handlers\EnumArrayHandler;
use AnzuSystems\CommonBundle\Serializer\Handler\Handlers\QueryEnumArrayHandler;
use AnzuSystems\CommonBundle\Tests\Data\Model\Enum\DummyEnum;
use AnzuSystems\SerializerBundle\Attributes\Serialize;

final class EnumArrayDto
{
    /**
     * @var list<DummyEnum>
     */
    #[Serialize(handler: EnumArrayHandler::class, type: DummyEnum::class)]
    public array $states = [];

    /**
     * @var list<DummyEnum>
     */
    #[Serialize(handler: QueryEnumArrayHandler::class, type: DummyEnum::class)]
    public array $queryStates = [];
}
