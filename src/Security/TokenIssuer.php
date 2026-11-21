<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\AccessToken;
use App\Entity\RefreshToken;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

final readonly class TokenIssuer
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        #[Autowire('%env(int:ACCESS_TOKEN_TTL)%')]
        private int $ttl,
        #[Autowire('%env(int:REFRESH_TOKEN_TTL)%')]
        private int $refreshTtl,
    ) {
        if ($this->ttl <= 0 || $this->refreshTtl <= 0) {
            throw new \LogicException('Token lifetimes must be positive.');
        }
    }

    /** @return array{token: string, expiresAt: string, refreshToken: string, refreshExpiresAt: string} */
    public function issue(User $user, ?string $verifiedPasswordHash = null): array
    {
        return $this->entityManager->wrapInTransaction(function () use ($user, $verifiedPasswordHash): array {
            if (null !== $verifiedPasswordHash) {
                // Serialize issuance with password changes and recheck the hash after acquiring the lock.
                $this->entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
                if (!hash_equals($verifiedPasswordHash, $user->getPassword() ?? '')) {
                    throw new UnauthorizedHttpException('Bearer', 'Invalid credentials');
                }
            }

            return $this->issueTokens($user);
        });
    }

    /** @return array{token: string, expiresAt: string, refreshToken: string, refreshExpiresAt: string} */
    public function refresh(string $rawToken): array
    {
        $refreshToken = $this->entityManager->getRepository(RefreshToken::class)->findOneBy(['tokenHash' => hash('sha256', $rawToken)]);
        if (null === $refreshToken) {
            throw new UnauthorizedHttpException('Bearer', 'Invalid refresh token.');
        }

        $tokens = $this->entityManager->wrapInTransaction(function () use ($refreshToken): ?array {
            $session = $refreshToken->getSession();
            // Use the same lock order as password changes: user, then session.
            $this->entityManager->lock($session->getUser(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($session, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($refreshToken);
            $now = new \DateTimeImmutable();
            if (!$session->isActive($now) || null === $session->getRefreshExpiresAt()) {
                return null;
            }
            if ($refreshToken->isUsed()) {
                $session->revoke();

                // Commit revocation before reporting a replay; throwing here would roll it back.
                return null;
            }
            $refreshToken->markUsed($now);

            return $this->issueTokens($session->getUser(), $session);
        });
        if (null === $tokens) {
            throw new UnauthorizedHttpException('Bearer', 'Invalid refresh token.');
        }

        return $tokens;
    }

    /** @return array{token: string, expiresAt: string, refreshToken: string, refreshExpiresAt: string} */
    private function issueTokens(User $user, ?AccessToken $session = null): array
    {
        $token = bin2hex(random_bytes(32));
        $refreshToken = bin2hex(random_bytes(32));
        $now = new \DateTimeImmutable();
        $expiresAt = $now->modify(sprintf('+%d seconds', $this->ttl));
        $refreshExpiresAt = $now->modify(sprintf('+%d seconds', $this->refreshTtl));
        $session ??= new AccessToken($user, hash('sha256', $token), $now, $expiresAt);
        $session->renewCredentials(hash('sha256', $token), $expiresAt, $refreshExpiresAt);
        $this->entityManager->persist($session);
        $this->entityManager->persist(new RefreshToken($session, hash('sha256', $refreshToken)));

        return [
            'token' => $token,
            'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
            'refreshToken' => $refreshToken,
            'refreshExpiresAt' => $refreshExpiresAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
