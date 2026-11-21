<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AccessToken;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AccessToken> */
class AccessTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccessToken::class);
    }

    public function revokeAll(User $user): void
    {
        $this->createQueryBuilder('t')->update()
            ->set('t.revokedAt', ':now')
            ->where('t.user = :user')->andWhere('t.revokedAt IS NULL')
            ->setParameter('user', $user)->setParameter('now', new \DateTimeImmutable())
            ->getQuery()->execute();
    }
}
