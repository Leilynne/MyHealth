<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\RefreshResource;
use App\Security\AuthRateLimiter;
use App\Security\TokenIssuer;

/** @implements ProcessorInterface<RefreshResource> */
final readonly class RefreshProcessor implements ProcessorInterface
{
    public function __construct(private TokenIssuer $tokenIssuer, private AuthRateLimiter $rateLimiter)
    {
    }

    /** @param RefreshResource $data */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RefreshResource
    {
        $this->rateLimiter->refresh();
        $issued = $this->tokenIssuer->refresh($data->refreshToken);
        $output = new RefreshResource();
        $output->token = $issued['token'];
        $output->expiresAt = $issued['expiresAt'];
        $output->refreshToken = $issued['refreshToken'];
        $output->refreshExpiresAt = $issued['refreshExpiresAt'];

        return $output;
    }
}
