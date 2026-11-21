<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use App\State\Auth\RefreshProcessor;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/token/refresh',
            status: 200,
            normalizationContext: ['groups' => [self::OUTPUT]],
            denormalizationContext: ['groups' => [self::INPUT]],
            processor: RefreshProcessor::class,
        ),
    ],
)]
class RefreshResource
{
    private const string INPUT = 'RefreshInput';
    private const string OUTPUT = 'RefreshOutput';

    #[Groups([self::INPUT, self::OUTPUT])]
    #[Assert\NotBlank]
    #[Assert\Regex('/^[a-f0-9]{64}$/D')]
    public string $refreshToken;

    #[Groups([self::OUTPUT])]
    public string $token;

    #[Groups([self::OUTPUT])]
    public string $expiresAt;

    #[Groups([self::OUTPUT])]
    public string $refreshExpiresAt;
}
