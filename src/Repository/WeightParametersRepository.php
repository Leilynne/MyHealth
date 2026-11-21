<?php

namespace App\Repository;

use App\Entity\WeightParameters;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends ServiceEntityRepository<WeightParameters>
 */
class WeightParametersRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WeightParameters::class);
    }

    public function save(WeightParameters $weightParameters): void
    {
        $this->getEntityManager()->persist($weightParameters);
        $this->getEntityManager()->flush();
    }

    public function createFilteredQueryBuilder(int $userId, ?\DateTimeImmutable $since = null): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('wp')
            ->where('wp.user = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('wp.date', 'DESC');

        if (null !== $since) {
            $queryBuilder->andWhere('wp.date >= :since')
                ->setParameter('since', $since);
        }

        return $queryBuilder->addOrderBy('wp.id', 'DESC');
    }
}
