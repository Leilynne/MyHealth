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
use App\Enum\ArmEnum;
use App\State\HeartParameters\HeartParametersAddProcessor;
use App\State\HeartParameters\HeartParametersCollectionProvider;
use App\State\HeartParameters\HeartParametersDeleteProcessor;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/heart-parameters',
            paginationEnabled: true,
            normalizationContext: ['groups' => [self::OUTPUT]],
            filters: [
                PeriodFilter::class,
            ],
            provider: HeartParametersCollectionProvider::class,
            parameters: [
                'datetimeFrom' => new QueryParameter(description: 'Inclusive first instant, RFC3339 with timezone.', schema: ['type' => 'string', 'format' => 'date-time']),
                'datetimeTo' => new QueryParameter(description: 'Exclusive last instant, RFC3339 with timezone. Requires datetimeFrom.', schema: ['type' => 'string', 'format' => 'date-time']),
            ],
        ),
        new Delete(
            uriTemplate: '/heart-parameters/{id}',
            requirements: ['id' => '\d+'],
            read: false,
            processor: HeartParametersDeleteProcessor::class,
        ),
        new Post(
            uriTemplate: '/heart-parameters',
            normalizationContext: ['groups' => [self::OUTPUT]],
            denormalizationContext: ['groups' => [self::INPUT]],
            processor: HeartParametersAddProcessor::class,
        ),
    ],
    exceptionToStatus: [
        UnauthorizedHttpException::class => 401,
    ],
)]
class HeartParametersResource
{
    private const string INPUT = 'Input';
    private const string OUTPUT = 'Output';

    #[Groups([self::OUTPUT])]
    #[ApiProperty(identifier: true)]
    public int $id;

    #[Groups([self::OUTPUT, self::INPUT])]
    #[Assert\Choice(callback: ArmEnum::class.'::stringCases')]
    #[Assert\NotBlank]
    public string $arm;

    #[Groups([self::OUTPUT, self::INPUT])]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(2147483647)]
    #[Assert\NotNull]
    public int $heartbeat;

    #[Groups([self::OUTPUT, self::INPUT])]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(2147483647)]
    #[Assert\NotNull]
    public int $systola;

    #[Groups([self::OUTPUT, self::INPUT])]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(2147483647)]
    #[Assert\NotNull]
    public int $diastola;

    #[Groups([self::OUTPUT])]
    public string $datetime;
}
