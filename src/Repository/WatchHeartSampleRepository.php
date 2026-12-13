<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\WatchHeartRecord;
use App\Entity\WatchHeartSample;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WatchHeartSample> */
class WatchHeartSampleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WatchHeartSample::class);
    }

    public function deleteForRecord(WatchHeartRecord $record): void
    {
        $this->createQueryBuilder('s')
            ->delete()
            ->where('s.record = :record')
            ->setParameter('record', $record)
            ->getQuery()->execute();
    }

    /** @param list<array{timeMs: int, bpm: int}> $samples */
    public function insertBatch(WatchHeartRecord $record, array $samples): void
    {
        if ([] === $samples) {
            return;
        }

        // A validated record contains up to 5000 samples. Insert them in one
        // statement without creating and tracking thousands of ORM entities.
        $values = [];
        $parameters = [];
        foreach ($samples as $position => $sample) {
            $values[] = '(?, ?, ?, ?, ?)';
            array_push($parameters, $record->getId(), $record->getUser()->getId(), $position, $sample['timeMs'], $sample['bpm']);
        }
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO watch_heart_sample (record_id, user_id, position, time_ms, bpm) VALUES '.implode(', ', $values),
            $parameters,
        );
    }

    /** Aggregate and deduplicate in PostgreSQL instead of loading raw samples into PHP. */
    public function summarize(int $userId, int $fromMs, int $toMs, int $bucketMs, ?string $source): array
    {
        $sourceFilter = null === $source ? '' : ' AND r.source_package = :source';
        $parameters = ['user' => $userId, 'from' => $fromMs, 'to' => $toMs, 'bucket' => $bucketMs];
        if (null !== $source) {
            $parameters['source'] = $source;
        }

        // The same provider/time can be imported by two phones. Prefer the newest source version,
        // rather than giving duplicated samples more weight in the mean and count.
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'WITH canonical AS (
                SELECT DISTINCT ON (r.source_package, s.time_ms) s.time_ms, s.bpm
                FROM watch_heart_sample s JOIN watch_heart_record r ON r.id = s.record_id
                WHERE s.user_id = :user AND s.time_ms >= :from AND s.time_ms < :to AND NOT r.deleted'.$sourceFilter.'
                ORDER BY r.source_package, s.time_ms, r.modified_ms DESC, r.sequence DESC, r.id DESC, s.position DESC
            ) SELECT FLOOR((time_ms - :from)::numeric / :bucket)::bigint AS bucket,
                MIN(bpm) AS minimum, MAX(bpm) AS maximum, AVG(bpm) AS average, COUNT(*) AS count,
                MIN(time_ms) AS first_ms, MAX(time_ms) AS last_ms
            FROM canonical GROUP BY bucket ORDER BY bucket',
            $parameters,
        );
    }
}
