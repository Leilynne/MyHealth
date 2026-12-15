<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\State\ExerciseSession\ExerciseSessionAddProcessor;
use App\State\ExerciseSession\ExerciseSessionCollectionProvider;
use App\State\ExerciseSession\ExerciseSessionTodayTotalKcalProvider;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '',
            paginationEnabled: true,
            normalizationContext: ['groups' => [self::OUTPUT]],
            provider: ExerciseSessionCollectionProvider::class,
            parameters: [
                'datetimeFrom' => new QueryParameter(description: 'Inclusive first instant, RFC3339 with timezone.', schema: ['type' => 'string', 'format' => 'date-time']),
                'datetimeTo' => new QueryParameter(description: 'Exclusive last instant, RFC3339 with timezone. Requires datetimeFrom.', schema: ['type' => 'string', 'format' => 'date-time']),
            ],
        ),
        new Get(
            uriTemplate: '/today-total',
            normalizationContext: ['groups' => [self::TOTAL]],
            provider: ExerciseSessionTodayTotalKcalProvider::class,
            parameters: [
                'date' => new QueryParameter(description: 'Calendar date YYYY-MM-DD. Defaults to today in timeZone.', schema: ['type' => 'string', 'format' => 'date']),
                'timeZone' => new QueryParameter(description: 'IANA viewing timezone. Defaults to UTC for older clients.', schema: ['type' => 'string']),
            ],
        ),
        new Post(
            uriTemplate: '',
            normalizationContext: ['groups' => [self::OUTPUT]],
            denormalizationContext: ['groups' => [self::INPUT]],
            processor: ExerciseSessionAddProcessor::class,
        ),
    ],
    routePrefix: '/exercise-session',
    exceptionToStatus: [
        UnauthorizedHttpException::class => 401,
    ],
)]
class ExerciseSessionResource
{
    private const string INPUT = 'Input';
    private const string OUTPUT = 'Output';
    private const string TOTAL = 'Total';

    #[Groups([self::OUTPUT, self::INPUT])]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(2147483647)]
    #[Assert\NotNull]
    public int $exerciseId;

    #[Groups([self::OUTPUT, self::INPUT])]
    #[Assert\Positive]
    #[Assert\LessThanOrEqual(2147483647)]
    #[Assert\NotNull]
    public int $duration;

    #[Groups([self::OUTPUT])]
    public int $totalKcal;

    #[Groups([self::OUTPUT])]
    public string $exerciseName;

    #[Groups([self::OUTPUT])]
    public string $performedAt;

    #[Groups([self::TOTAL])]
    public int $totalTodayKcal;
}
