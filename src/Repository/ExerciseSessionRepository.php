<?php

namespace App\Repository;

use App\Entity\ExerciseSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExerciseSession>
 */
class ExerciseSessionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExerciseSession::class);
    }

    public function save(ExerciseSession $exerciseSession): void
    {
        $this->getEntityManager()->persist($exerciseSession);
        $this->getEntityManager()->flush();
    }

    public function totalKcalSince(int $userId, \DateTimeImmutable $since): float
    {
        return (float) $this->createFilteredQueryBuilder($userId, $since)
            ->select('COALESCE(SUM(e.kcalPerHour * (es.duration / 60.0)), 0)')
            ->resetDQLPart('orderBy')
            ->getQuery()->getSingleScalarResult();
    }

    public function createFilteredQueryBuilder(int $userId, ?\DateTimeImmutable $since = null, ?\DateTimeImmutable $until = null): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('es')
            ->leftJoin('es.exercise', 'e')
            ->select('es', 'e');

        $queryBuilder->where('es.user = :userId')
            ->setParameter('userId', $userId);

        if (null !== $since) {
            $queryBuilder->andWhere('es.performedAt >= :since')
                ->setParameter('since', $since);
        }

        if (null !== $until) {
            $queryBuilder->andWhere('es.performedAt < :until')
                ->setParameter('until', $until);
        }

        $queryBuilder->orderBy('es.performedAt', 'DESC');

        return $queryBuilder->addOrderBy('es.id', 'DESC');
    }
}
