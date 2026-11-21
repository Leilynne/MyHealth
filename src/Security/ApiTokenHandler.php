<?php

declare(strict_types=1);

namespace App\Security;

use App\Repository\AccessTokenRepository;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

readonly class ApiTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private AccessTokenRepository $tokenRepository,
    ) {
    }

    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        $session = $this->tokenRepository->findOneBy(['tokenHash' => hash('sha256', $accessToken)]);

        if (null === $session || !$session->isValid(new \DateTimeImmutable())) {
            throw new BadCredentialsException('Invalid access token.');
        }

        return new UserBadge($session->getUser()->getUserIdentifier());
    }
}
