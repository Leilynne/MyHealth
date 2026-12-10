<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiResource\Filter\PeriodFilter;
use App\State\WeightParameters\WeightParametersAddProcessor;
use App\State\WeightParameters\WeightParametersCollectionProvider;
use App\State\WeightParameters\WeightParametersDeleteProcessor;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/weight-parameters',
            paginationEnabled: true,
            normalizationContext: ['groups' => [self::OUTPUT]],
            filters: [
                PeriodFilter::class,
            ],
            provider: WeightParametersCollectionProvider::class,
            parameters: [
                'datetimeFrom' => new QueryParameter(description: 'Inclusive first instant, RFC3339 with timezone.', schema: ['type' => 'string', 'format' => 'date-time']),
                'datetimeTo' => new QueryParameter(description: 'Exclusive last instant, RFC3339 with timezone. Requires datetimeFrom.', schema: ['type' => 'string', 'format' => 'date-time']),
            ],
        ),
        new Delete(
            uriTemplate: '/weight-parameters/{id}',
            requirements: ['id' => '\d+'],
            read: false,
            processor: WeightParametersDeleteProcessor::class,
        ),
        new Post(
            uriTemplate: '/weight-parameters',
            normalizationContext: ['groups' => [self::OUTPUT]],
            denormalizationContext: ['groups' => [self::INPUT]],
            processor: WeightParametersAddProcessor::class,
        ),
    ],
    exceptionToStatus: [
        UnauthorizedHttpException::class => 401,
    ],
)]
class WeightParametersResource
{
    private const string INPUT = 'Input';
    private const string OUTPUT = 'Output';

    #[Groups([self::OUTPUT])]
    #[ApiProperty(identifier: true)]
    public int $id;

    #[Groups([self::OUTPUT, self::INPUT])]
    #[Assert\Positive]
    #[Assert\NotNull]
    public float $weight;

    #[Groups([self::OUTPUT])]
    public string $datetime;
}
