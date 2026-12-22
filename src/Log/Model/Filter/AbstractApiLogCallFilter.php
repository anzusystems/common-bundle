<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model\Filter;

use AnzuSystems\CommonBundle\Exception\ValidationException;
use AnzuSystems\CommonBundle\Log\Finder\ApiLogFinder;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogEvent;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogOutcome;
use AnzuSystems\CommonBundle\Model\Enum\McpAuthMethod;
use AnzuSystems\CommonBundle\Serializer\Handler\Handlers\QueryEnumArrayHandler;
use AnzuSystems\SerializerBundle\Attributes\Serialize;
use AnzuSystems\SerializerBundle\Handler\Handlers\ArrayStringHandler;
use DateTimeImmutable;
use Symfony\Component\Validator\Constraints as Assert;

abstract class AbstractApiLogCallFilter
{
    public const int CONTEXT_IDS_MAX = 50;

    #[Serialize]
    public ApiLogChannel $channel = ApiLogChannel::Default;

    #[Serialize]
    public ?DateTimeImmutable $from = null;

    #[Serialize]
    public ?DateTimeImmutable $to = null;

    #[Serialize]
    public ?McpAuthMethod $credentialType = null;

    #[Serialize]
    public ?int $credentialId = null;

    #[Serialize]
    public ?string $credentialName = null;

    #[Serialize]
    public ?string $operation = null;

    #[Serialize]
    public ?string $ip = null;

    /**
     * @var list<ApiLogOutcome>
     */
    #[Serialize(handler: QueryEnumArrayHandler::class, type: ApiLogOutcome::class)]
    public array $outcomes = [];

    /**
     * @var list<ApiLogEvent>
     */
    #[Serialize(handler: QueryEnumArrayHandler::class, type: ApiLogEvent::class)]
    public array $events = [];

    /**
     * @var list<string>
     */
    #[Serialize(handler: ArrayStringHandler::class)]
    #[Assert\Count(max: self::CONTEXT_IDS_MAX, maxMessage: ValidationException::ERROR_FIELD_RANGE_MAX)]
    public array $contextIds = [];

    #[Serialize]
    #[Assert\Range(notInRangeMessage: ValidationException::ERROR_FIELD_INVALID, min: ApiLogFinder::LIMIT_MIN, max: ApiLogFinder::LIMIT_MAX)]
    public int $limit = ApiLogFinder::LIMIT_DEFAULT;

    #[Serialize]
    #[Assert\PositiveOrZero(message: ValidationException::ERROR_FIELD_RANGE_MIN)]
    public int $offset = 0;
}
