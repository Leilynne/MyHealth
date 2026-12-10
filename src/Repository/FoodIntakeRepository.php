<?php

namespace App\Repository;

use App\Entity\FoodIntake;
use App\Enum\FoodIntakeTypeEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @extends ServiceEntityRepository<FoodIntake>
 */
class FoodIntakeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FoodIntake::class);
    }

    public function save(FoodIntake $foodIntake): void
    {
        $this->getEntityManager()->persist($foodIntake);
        $this->getEntityManager()->flush();
    }

    public function findByIdAndUserId(int $id, int $userId): FoodIntake
    {
        return $this->findOneBy(['id' => $id, 'user' => $userId]) ?? throw new NotFoundHttpException();
    }

    public function remove(FoodIntake $foodIntake): void
    {
        $this->getEntityManager()->remove($foodIntake);
        $this->getEntityManager()->flush();
    }

    public function createFilteredQueryBuilder(int $userId, ?\DateTimeImmutable $since = null, ?\DateTimeImmutable $until = null): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('fi')
            ->leftJoin('fi.food', 'f')
            ->select('fi', 'f')
            ->where('fi.user = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('fi.date', 'ASC')
            ->addOrderBy('fi.type', 'DESC')
            ->addOrderBy('fi.id', 'ASC');

        if (null !== $since) {
            $queryBuilder->andWhere('fi.date >= :since')
                ->setParameter('since', $since);
        }

        if (null !== $until) {
            $queryBuilder->andWhere('fi.date <= :until')
                ->setParameter('until', $until);
        }

        return $queryBuilder;
    }

    /** @return array{calories: float, fats: float, carbohydrates: float, proteins: float} */
    public function totals(int $userId, \DateTimeImmutable $since, \DateTimeImmutable $until): array
    {
        $result = $this->createFilteredQueryBuilder($userId, $since, $until)
            ->select('COALESCE(SUM(f.calories * (fi.amount / 100.0)), 0) AS calories')
            ->addSelect('COALESCE(SUM(f.fats * (fi.amount / 100.0)), 0) AS fats')
            ->addSelect('COALESCE(SUM(f.carbohydrates * (fi.amount / 100.0)), 0) AS carbohydrates')
            ->addSelect('COALESCE(SUM(f.proteins * (fi.amount / 100.0)), 0) AS proteins')
            ->resetDQLPart('orderBy')
            ->getQuery()->getSingleResult();

        return array_map(floatval(...), $result);
    }

    public function removeByFilters(int $userId, FoodIntakeTypeEnum $foodIntakeType, \DateTimeImmutable $date): void
    {
        $this->createQueryBuilder('fi')
            ->delete()
            ->where('fi.user = :userId')
            ->setParameter('userId', $userId)
            ->andWhere('fi.type = :type')
            ->setParameter('type', $foodIntakeType)
            ->andWhere('fi.date = :date')
            ->setParameter('date', $date->format('Y-m-d'))
            ->getQuery()
            ->execute();
    }
}
