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
        parent::__construct(
            $registry,
            ExerciseSession::class,
        );
    }

    public function save(ExerciseSession $exerciseSession): void
    {
        $this->getEntityManager()->persist($exerciseSession);
        $this->getEntityManager()->flush();
    }

    public function totalKcalBetween(int $userId, \DateTimeImmutable $since, \DateTimeImmutable $until): float
    {
        return (float) $this->createFilteredQueryBuilder($userId, $since, $until)
            ->select('COALESCE(SUM(e.kcalPerHour * (es.duration / 60.0)), 0)')
            ->resetDQLPart('orderBy')
            ->getQuery()->getSingleScalarResult();
    }

    public function createFilteredQueryBuilder(
        int $userId,
        ?\DateTimeImmutable $since = null,
        ?\DateTimeImmutable $until = null,
    ): QueryBuilder {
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

    public function findByIdAndUserId(int $id, int $userId): ExerciseSession
    {
        return $this->findOneBy([
            'id' => $id,
            'user' => $userId,
        ]) ?? throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }

    public function activityRows(
        int $userId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        ?int $limit = null,
    ): array {
        $qb = $this->createFilteredQueryBuilder(
            $userId,
            $from->setTimezone(new \DateTimeZone('UTC')),
            $to->setTimezone(new \DateTimeZone('UTC')),
        )
            ->select('es.id, es.performedAt, es.duration, e.name, e.kcalPerHour')
            ->addOrderBy('es.id', 'DESC');
        if (null !== $limit) {
            $qb->setMaxResults($limit);
        }

        return $qb->getQuery()->getArrayResult();
    }

    public function activityCount(int $userId, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $this->createFilteredQueryBuilder(
            $userId,
            $from->setTimezone(new \DateTimeZone('UTC')),
            $to->setTimezone(new \DateTimeZone('UTC')),
        )
            ->select('COUNT(es.id)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
