<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\State\Activity\WatchActivityImportProcessor;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/watch-activity/import',
            status: 200,
            normalizationContext: ['groups' => ['activity:output']],
            denormalizationContext: ['groups' => ['activity:input']],
            processor: WatchActivityImportProcessor::class,
        ),
    ],
    formats: ['json' => ['application/json', 'application/ld+json']],
    security: "is_granted('ROLE_USER')",
)]
final class WatchActivityImportResource
{
    #[Groups(['activity:input', 'activity:output'])]
    public string $installationId = '';
    /** @var list<array<string, mixed>> */
    #[Groups(['activity:input'])]
    public array $records = [];
    /** @var list<array{kind: string, recordId: string, sequence: int}> */
    #[Groups(['activity:output'])]
    public array $acknowledged = [];
    #[Groups(['activity:output'])]
    public int $applied = 0;
}
