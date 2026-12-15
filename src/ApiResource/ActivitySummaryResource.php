<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use App\State\Activity\ActivitySummaryProvider;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/activity-summary',
            queryParameterValidationEnabled: false,
            normalizationContext: ['skip_null_values' => false],
            provider: ActivitySummaryProvider::class,
            parameters: [
                'date' => new QueryParameter(description: 'Single calendar date YYYY-MM-DD, mutually exclusive with dateFrom/dateTo.'),
                'dateFrom' => new QueryParameter(description: 'Inclusive first date, YYYY-MM-DD.'),
                'dateTo' => new QueryParameter(description: 'Inclusive last date, YYYY-MM-DD. Up to 366 days.'),
                'timeZone' => new QueryParameter(description: 'IANA timezone, defaults to UTC.'),
            ],
        ),
    ],
    formats: ['json' => ['application/json', 'application/ld+json']],
    security: "is_granted('ROLE_USER')",
)]
final class ActivitySummaryResource
{
    /** @param list<array<string, mixed>> $days */
    public function __construct(
        public string $timeZone,
        public array $days,
    ) {
    }
}
