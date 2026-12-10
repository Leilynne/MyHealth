<?php

namespace App\Repository;

use App\Entity\HeartParameters;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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

    public function findByIdAndUserId(int $id, int $userId): HeartParameters
    {
        return $this->findOneBy(['id' => $id, 'user' => $userId]) ?? throw new NotFoundHttpException();
    }

    public function remove(HeartParameters $measurement): void
    {
        $this->getEntityManager()->remove($measurement);
        $this->getEntityManager()->flush();
    }

    public function createFilteredQueryBuilder(int $userId, ?\DateTimeImmutable $since = null, ?\DateTimeImmutable $until = null): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('hp')
            ->where('hp.user = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('hp.date', 'DESC');

        if (null !== $since) {
            $queryBuilder->andWhere('hp.date >= :since')
                ->setParameter('since', $since);
        }

        if (null !== $until) {
            $queryBuilder->andWhere('hp.date < :until')
                ->setParameter('until', $until);
        }

        return $queryBuilder->addOrderBy('hp.id', 'DESC');
    }
}
