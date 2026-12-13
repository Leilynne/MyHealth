<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use App\State\WatchHeart\WatchHeartSummaryProvider;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/watch-heart/summary',
            // The provider validates dependent bounds and preserves the existing 400 responses.
            queryParameterValidationEnabled: false,
            normalizationContext: ['skip_null_values' => false],
            provider: WatchHeartSummaryProvider::class,
            parameters: [
                'fromMs' => new QueryParameter(description: 'Inclusive first instant, Unix milliseconds.', required: true),
                'toMs' => new QueryParameter(description: 'Exclusive last instant, Unix milliseconds. At most 366 days after fromMs.', required: true),
                'maxPoints' => new QueryParameter(description: 'Maximum chart points, between 16 and 1000. Defaults to 512.'),
                'sourcePackage' => new QueryParameter(description: 'Optional Android package of the data source.'),
            ],
        ),
    ],
    formats: ['json' => ['application/json', 'application/ld+json']],
    security: "is_granted('ROLE_USER')",
)]
final class WatchHeartSummaryResource
{
    /** @param list<array<string, int|float>> $points */
    public function __construct(
        public int $fromMs,
        public int $toMs,
        public int $bucketMs,
        public ?string $sourcePackage,
        public int $totalSamples,
        public ?int $lastSampleMs,
        public array $points,
    ) {
    }
}
