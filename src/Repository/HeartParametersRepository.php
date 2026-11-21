<?php

namespace App\Repository;

use App\Entity\HeartParameters;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;

/**
 * @extends ServiceEntityRepository<HeartParameters>
 */
class HeartParametersRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HeartParameters::class);
    }

    public function save(HeartParameters $heartParameters): void
    {
        $this->getEntityManager()->persist($heartParameters);
        $this->getEntityManager()->flush();
    }

    public function createFilteredQueryBuilder(int $userId, ?\DateTimeImmutable $since = null): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('hp')
            ->where('hp.user = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('hp.date', 'DESC');

        if (null !== $since) {
            $queryBuilder->andWhere('hp.date >= :since')
                ->setParameter('since', $since);
        }

        return $queryBuilder->addOrderBy('hp.id', 'DESC');
    }
}
