<?php

namespace App\Repository;

use App\Entity\ExerciseSession;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;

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

    /**
     * @return array<int, ExerciseSession>
     */
    public function findByFilters(int $userId, ?\DateTimeImmutable $since = null): array
    {
        return $this->createFilteredQueryBuilder($userId, $since)->getQuery()->getResult();
    }

    public function createFilteredQueryBuilder(int $userId, ?\DateTimeImmutable $since = null): QueryBuilder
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

        $queryBuilder->orderBy('es.performedAt', 'DESC');

        return $queryBuilder->addOrderBy('es.id', 'DESC');
    }
}
