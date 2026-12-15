<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\WatchActivityRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @extends ServiceEntityRepository<WatchActivityRecord> */
class WatchActivityRecordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct(
            $registry,
            WatchActivityRecord::class,
        );
    }

    public function lockForImport(int $userId, string $installation, array $record): WatchActivityRecord
    {
        // The only native write: concurrent first imports must not abort the batch on a unique violation.
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO watch_activity_record
                (user_id, installation_id, external_id, kind, source_package, sequence, payload_hash, deleted, hidden)
                VALUES (?, ?, ?, ?, ?, 0, ?, true, false)
                ON CONFLICT (user_id, installation_id, external_id, kind) DO NOTHING',
            [
                $userId,
                $installation,
                $record['recordId'],
                $record['kind'],
                $record['sourcePackage'],
                str_repeat('0', 64),
            ],
        );

        return $this->createQueryBuilder('r')
            ->where('r.user = :user')
            ->andWhere('r.installationId = :installation')
            ->andWhere('r.externalId = :external')
            ->andWhere('r.kind = :kind')
            ->setParameter('user', $userId)
            ->setParameter('installation', $installation)
            ->setParameter('external', $record['recordId'])
            ->setParameter('kind', $record['kind'])
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getSingleResult();
    }

    public function workoutQuery(int $userId, int $from, int $to): QueryBuilder
    {
        $newer = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('n.id')
            ->from(WatchActivityRecord::class, 'n')
            ->where('n.user = r.user')
            ->andWhere("n.kind = 'exercise'")
            ->andWhere('n.sourcePackage = r.sourcePackage')
            ->andWhere('n.startMs = r.startMs')
            ->andWhere('n.endMs = r.endMs')
            ->andWhere('n.exerciseType = r.exerciseType')
            ->andWhere('n.deleted = false')
            ->andWhere(
                '(n.modifiedMs > r.modifiedMs'
                .' OR (n.modifiedMs = r.modifiedMs AND n.sequence > r.sequence)'
                .' OR (n.modifiedMs = r.modifiedMs AND n.sequence = r.sequence AND n.id > r.id))'
            );

        return $this->createQueryBuilder('r')
            ->where("r.user = :user AND r.kind = 'exercise' AND r.deleted = false AND r.hidden = false")
            ->andWhere('r.startMs >= :from AND r.startMs < :to')
            ->andWhere('NOT EXISTS ('.$newer->getDQL().')')
            ->setParameter('user', $userId)
            ->setParameter('from', $from)
            ->setParameter('to', $to);
    }

    public function workoutRows(int $userId, int $from, int $to, int $limit): array
    {
        return $this->workoutQuery($userId, $from, $to)
            ->select('r.id, r.sourcePackage, r.startMs, r.endMs, r.exerciseType, r.title')
            ->orderBy('r.startMs', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();
    }

    public function workoutCount(int $userId, int $from, int $to): int
    {
        return (int) $this->workoutQuery($userId, $from, $to)
            ->select('COUNT(r.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function energyRows(int $userId, int $from, int $to): array
    {
        // Scalar hydration, one day at a time: avoid tracking minute-level records in the UnitOfWork.
        return $this->createQueryBuilder('r')
            ->select('r.id, r.startMs, r.endMs, r.modifiedMs, r.sequence, r.energyKcal')
            ->where('r.user = :user')
            ->andWhere("r.kind = 'total'")
            ->andWhere('r.deleted = false')
            ->andWhere('r.startMs < :to')
            ->andWhere('r.endMs > :from')
            ->andWhere('r.startMs >= :earliest')
            ->setParameter('user', $userId)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('earliest', $from - 7 * 86400000)
            ->getQuery()
            ->getArrayResult();
    }

    public function findWorkout(int $userId, int $id): WatchActivityRecord
    {
        return $this->findOneBy([
            'id' => $id,
            'user' => $userId,
            'kind' => 'exercise',
        ]) ?? throw new NotFoundHttpException();
    }

    public function suppressed(WatchActivityRecord $record, int $userId): bool
    {
        return (int) $this->matchingWorkout($record, $userId)
            ->select('COUNT(r.id)')
            ->andWhere('r.hidden = true')
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function hideWorkout(WatchActivityRecord $record, int $userId): void
    {
        foreach ($this->matchingWorkout($record, $userId)->getQuery()->getResult() as $copy) {
            $copy->hide();
        }
        $record->hide();
    }

    private function matchingWorkout(WatchActivityRecord $record, int $userId): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->where('r.user = :user')
            ->andWhere("r.kind = 'exercise'")
            ->andWhere('r.sourcePackage = :source')
            ->andWhere('r.startMs = :from')
            ->andWhere('r.endMs = :to')
            ->andWhere('r.exerciseType = :type')
            ->setParameter('user', $userId)
            ->setParameter('source', $record->getSourcePackage())
            ->setParameter('from', $record->getStartMs())
            ->setParameter('to', $record->getEndMs())
            ->setParameter('type', $record->getExerciseType());
    }
}
