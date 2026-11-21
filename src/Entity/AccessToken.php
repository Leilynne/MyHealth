<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AccessTokenRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AccessTokenRepository::class)]
class AccessToken
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private int $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $refreshExpiresAt = null;

    public function __construct(
        #[ORM\ManyToOne(cascade: ['persist'])]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(length: 64, unique: true)]
        private string $tokenHash,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function revoke(): void
    {
        $this->revokedAt = new \DateTimeImmutable();
    }

    public function getRefreshExpiresAt(): ?\DateTimeImmutable
    {
        return $this->refreshExpiresAt;
    }

    public function renewCredentials(string $tokenHash, \DateTimeImmutable $expiresAt, \DateTimeImmutable $refreshExpiresAt): void
    {
        $this->tokenHash = $tokenHash;
        $this->expiresAt = $expiresAt;
        $this->refreshExpiresAt = $refreshExpiresAt;
    }

    public function isActive(\DateTimeImmutable $now): bool
    {
        return null === $this->revokedAt && ($this->refreshExpiresAt ?? $this->expiresAt) > $now;
    }

    public function isValid(\DateTimeImmutable $now): bool
    {
        return $this->isActive($now) && $this->expiresAt > $now;
    }
}
