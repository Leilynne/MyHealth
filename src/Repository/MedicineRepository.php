<?php

namespace App\Repository;

use App\Entity\Medicine;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @extends ServiceEntityRepository<Medicine>
 */
class MedicineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Medicine::class);
    }

    public function save(Medicine $medicine): void
    {
        $this->getEntityManager()->persist($medicine);
        $this->getEntityManager()->flush();
    }

    public function createFilteredQueryBuilder(?string $partialName = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('m');

        if ($partialName) {
            $partialName = trim(mb_strtolower($partialName));
            $qb->andWhere('LOWER(m.name) LIKE :partialName')
                ->setParameter('partialName', "%$partialName%");
        }

        return $qb->orderBy('m.name', 'ASC')->addOrderBy('m.id', 'ASC');
    }

    public function findById(int $id): Medicine
    {
        return $this->find($id) ?? throw new NotFoundHttpException();
    }
}
