<?php

declare(strict_types=1);

namespace AnzuSystems\CommonBundle\Log\Repository;

use AnzuSystems\CommonBundle\Helper\MongoHelper;
use AnzuSystems\CommonBundle\Log\Model\ApiLog;
use AnzuSystems\CommonBundle\Log\Model\ApiLogValueCount;
use DateTimeImmutable;
use MongoDB\Builder\Accumulator;
use MongoDB\Builder\Accumulator\TopNAccumulator;
use MongoDB\Builder\Expression;
use MongoDB\Builder\Pipeline;
use MongoDB\Builder\Query;
use MongoDB\Builder\Type\FieldQueryInterface;
use MongoDB\Builder\Type\Sort;
use MongoDB\Collection as MongoCollection;

abstract readonly class AbstractApiLogRepository
{
    protected const string KEY_VALUE = 'value';
    protected const string RESULT_COUNT = 'count';
    protected const array RAW_ARRAY_TYPE_MAP = [
        'root' => 'array',
        'document' => 'array',
        'array' => 'array',
    ];

    public function __construct(
        protected MongoCollection $apiLogCollection,
    ) {
    }

    /**
     * @return array<string, FieldQueryInterface>
     */
    protected function createWindowQueries(DateTimeImmutable $from, DateTimeImmutable $until, bool $untilIncluded): array
    {
        return [
            ApiLog::FIELD_DATETIME => Query::fieldQuery(
                Query::gte($from),
                $untilIncluded ? Query::lte($until) : Query::lt($until),
            ),
            MongoHelper::FIELD_ID => Query::fieldQuery(
                Query::gte(MongoHelper::minObjectIdFor($from)),
                Query::lte(MongoHelper::maxObjectIdFor($until)),
            ),
        ];
    }

    protected function createTopValues(int $limit, string $valuePath): TopNAccumulator
    {
        return Accumulator::topN(
            n: $limit,
            sortBy: [
                self::RESULT_COUNT => Sort::Desc,
                $valuePath => Sort::Asc,
            ],
            output: [
                self::KEY_VALUE => Expression::fieldPath($valuePath),
                self::RESULT_COUNT => Expression::intFieldPath(self::RESULT_COUNT),
            ],
        );
    }

    /**
     * @param list<array<string, mixed>> $valueCounts
     *
     * @return list<ApiLogValueCount>
     */
    protected function createValueCounts(array $valueCounts): array
    {
        return array_map(
            static fn (array $valueCount): ApiLogValueCount => new ApiLogValueCount(
                value: $valueCount[self::KEY_VALUE] ?? null,
                count: (int) $valueCount[self::RESULT_COUNT],
            ),
            $valueCounts,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function aggregate(Pipeline $pipeline, int $maxTimeMs): array
    {
        return $this->apiLogCollection->aggregate($pipeline, [
            'maxTimeMS' => $maxTimeMs,
            'typeMap' => self::RAW_ARRAY_TYPE_MAP,
        ])->toArray() |> array_values(...);
    }
}
