<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Model\Filter;

use AnzuSystems\CommonBundle\Exception\ValidationException;
use AnzuSystems\CommonBundle\Log\Finder\ApiLogFinder;
use AnzuSystems\CommonBundle\Model\Enum\ApiLogChannel;
use AnzuSystems\SerializerBundle\Attributes\Serialize;
use AnzuSystems\SerializerBundle\Handler\Handlers\ArrayStringHandler;
use DateTimeImmutable;
use Symfony\Component\Validator\Constraints as Assert;

final class ApiLogAuthFailureFilter
{
    #[Serialize]
    public ApiLogChannel $channel = ApiLogChannel::Default;

    #[Serialize]
    public ?DateTimeImmutable $from = null;

    #[Serialize]
    public ?DateTimeImmutable $to = null;

    #[Serialize]
    public ?int $userId = null;

    /**
     * @var list<string>
     */
    #[Serialize(handler: ArrayStringHandler::class)]
    public array $failureReasons = [];

    #[Serialize]
    #[Assert\Range(notInRangeMessage: ValidationException::ERROR_FIELD_INVALID, min: ApiLogFinder::LIMIT_MIN, max: ApiLogFinder::LIMIT_MAX)]
    public int $limit = ApiLogFinder::LIMIT_DEFAULT;

    #[Serialize]
    #[Assert\PositiveOrZero(message: ValidationException::ERROR_FIELD_RANGE_MIN)]
    public int $offset = 0;
}
