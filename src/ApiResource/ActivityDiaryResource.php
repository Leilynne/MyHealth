<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use App\State\Activity\ActivityDiaryDeleteProcessor;
use App\State\Activity\ActivityDiaryProvider;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/activity-diary',
            queryParameterValidationEnabled: false,
            normalizationContext: ['skip_null_values' => false],
            provider: ActivityDiaryProvider::class,
            parameters: [
                'date' => new QueryParameter(description: 'Single calendar date YYYY-MM-DD, mutually exclusive with dateFrom/dateTo.'),
                'dateFrom' => new QueryParameter(description: 'Inclusive first date, YYYY-MM-DD.'),
                'dateTo' => new QueryParameter(description: 'Inclusive last date, YYYY-MM-DD. Up to 366 days.'),
                'timeZone' => new QueryParameter(description: 'IANA timezone, defaults to UTC.'),
                'page' => new QueryParameter(description: 'Page, defaults to 1. Maximum 1000.'),
                'itemsPerPage' => new QueryParameter(description: 'Page size, 1..100. Defaults to 30.'),
            ],
        ),
        new Delete(
            uriTemplate: '/activity-diary/{source}/{id}',
            requirements: ['source' => 'manual|watch', 'id' => '\d+'],
            read: false,
            processor: ActivityDiaryDeleteProcessor::class,
        ),
    ],
    formats: ['json' => ['application/json', 'application/ld+json']],
    security: "is_granted('ROLE_USER')",
)]
final class ActivityDiaryResource
{
    /** @param list<array<string, mixed>> $member */
    public function __construct(
        public array $member = [],
        public int $totalItems = 0,
        public int $page = 1,
        public int $itemsPerPage = 30,
    ) {
    }
}
