<?php

namespace App\Repository;

use App\Entity\WeightParameters;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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

    public function findByIdAndUserId(int $id, int $userId): WeightParameters
    {
        return $this->findOneBy(['id' => $id, 'user' => $userId]) ?? throw new NotFoundHttpException();
    }

    public function remove(WeightParameters $measurement): void
    {
        $this->getEntityManager()->remove($measurement);
        $this->getEntityManager()->flush();
    }

    public function createFilteredQueryBuilder(int $userId, ?\DateTimeImmutable $since = null, ?\DateTimeImmutable $until = null): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('wp')
            ->where('wp.user = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('wp.date', 'DESC');

        if (null !== $since) {
            $queryBuilder->andWhere('wp.date >= :since')
                ->setParameter('since', $since);
        }

        if (null !== $until) {
            $queryBuilder->andWhere('wp.date < :until')
                ->setParameter('until', $until);
        }

        return $queryBuilder->addOrderBy('wp.id', 'DESC');
    }
}
