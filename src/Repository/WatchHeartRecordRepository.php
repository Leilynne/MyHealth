<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\WatchHeartRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WatchHeartRecord> */
class WatchHeartRecordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WatchHeartRecord::class);
    }

    /** Must run inside the transaction that applies the import. */
    public function lockForImport(int $userId, string $installationId, string $externalId, string $sourcePackage): WatchHeartRecord
    {
        // A missing row cannot be locked through ORM. The unique key and ON CONFLICT
        // serialize competing first imports without aborting the transaction.
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO watch_heart_record (user_id, installation_id, external_id, source_package, sequence, payload_hash, deleted) VALUES (?, ?, ?, ?, 0, ?, true) ON CONFLICT (user_id, installation_id, external_id) DO NOTHING',
            [$userId, $installationId, $externalId, $sourcePackage, str_repeat('0', 64)],
        );

        return $this->createQueryBuilder('r')
            ->where('r.user = :user')
            ->andWhere('r.installationId = :installation')
            ->andWhere('r.externalId = :external')
            ->setParameter('user', $userId)
            ->setParameter('installation', $installationId)
            ->setParameter('external', $externalId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            // Refresh any previously managed instance after acquiring the lock.
            ->setHint(Query::HINT_REFRESH, true)
            ->getSingleResult();
    }
}
