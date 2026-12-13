<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\State\WatchHeart\WatchHeartImportProcessor;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/watch-heart/import',
            status: 200,
            normalizationContext: ['groups' => [self::OUTPUT]],
            denormalizationContext: ['groups' => [self::INPUT]],
            processor: WatchHeartImportProcessor::class,
        ),
    ],
    formats: ['json' => ['application/json', 'application/ld+json']],
    security: "is_granted('ROLE_USER')",
)]
final class WatchHeartImportResource
{
    private const string INPUT = 'watch-heart:input';
    private const string OUTPUT = 'watch-heart:output';

    #[Groups([self::INPUT, self::OUTPUT])]
    #[ApiProperty(required: true, openapiContext: ['type' => 'string', 'format' => 'uuid'])]
    public string $installationId = '';

    /** @var list<array<string, mixed>> */
    #[Groups([self::INPUT])]
    #[ApiProperty(required: true, openapiContext: ['type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => ['type' => 'object']])]
    public array $records = [];

    /** @var list<array{recordId: string, sequence: int}> */
    #[Groups([self::OUTPUT])]
    public array $acknowledged = [];

    #[Groups([self::OUTPUT])]
    public int $applied = 0;
}
