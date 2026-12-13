<?php

declare(strict_types=1);

namespace App\WatchHeart;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final readonly class WatchHeartStorage
{
    public function __construct(private Connection $connection)
    {
    }

    public function import(int $userId, array $batch): array
    {
        return $this->connection->transactional(function () use ($userId, $batch): array {
            $acknowledged = [];
            $applied = 0;
            foreach ($batch['records'] as $record) {
                $key = ['user_id' => $userId, 'installation_id' => $batch['installationId'], 'external_id' => $record['recordId']];
                $this->connection->executeStatement(
                    'INSERT INTO watch_heart_record (user_id, installation_id, external_id, source_package, sequence, payload_hash, deleted) VALUES (?, ?, ?, ?, 0, ?, true) ON CONFLICT (user_id, installation_id, external_id) DO NOTHING',
                    [$userId, $batch['installationId'], $record['recordId'], $record['sourcePackage'], str_repeat('0', 64)],
                );
                $stored = $this->connection->fetchAssociative(
                    'SELECT id, sequence, payload_hash FROM watch_heart_record WHERE user_id = ? AND installation_id = ? AND external_id = ? FOR UPDATE',
                    array_values($key),
                );
                $acknowledged[] = ['recordId' => $record['recordId'], 'sequence' => $record['sequence']];
                if ((int) $stored['sequence'] > $record['sequence']) {
                    continue;
                }
                if ((int) $stored['sequence'] === $record['sequence']) {
                    if ($stored['payload_hash'] !== $record['hash']) {
                        throw new ConflictHttpException('A sequence was reused with different content.');
                    }
                    continue;
                }
                $id = (int) $stored['id'];
                $this->connection->executeStatement(
                    'UPDATE watch_heart_record SET source_package = ?, sequence = ?, payload_hash = ?, deleted = ?, start_ms = ?, end_ms = ?, modified_ms = ?, device = ? WHERE id = ?',
                    [$record['sourcePackage'], $record['sequence'], $record['hash'], $record['deleted'] ? 'true' : 'false',
                        $record['startMs'] ?? null, $record['endMs'] ?? null, $record['modifiedMs'] ?? null,
                        isset($record['device']) ? json_encode($record['device'], JSON_THROW_ON_ERROR) : null, $id],
                );
                $this->connection->delete('watch_heart_sample', ['record_id' => $id]);
                if (!$record['deleted']) {
                    $values = [];
                    $parameters = [];
                    foreach ($record['samples'] as $position => $sample) {
                        $values[] = '(?, ?, ?, ?, ?)';
                        array_push($parameters, $id, $userId, $position, $sample['timeMs'], $sample['bpm']);
                    }
                    $this->connection->executeStatement(
                        'INSERT INTO watch_heart_sample (record_id, user_id, position, time_ms, bpm) VALUES '.implode(', ', $values),
                        $parameters,
                    );
                }
                ++$applied;
            }

            return ['installationId' => $batch['installationId'], 'acknowledged' => $acknowledged, 'applied' => $applied];
        });
    }

    public function summary(int $userId, int $fromMs, int $toMs, int $maxPoints, ?string $source): array
    {
        $bucketMs = max(60000, (int) ceil(($toMs - $fromMs) / $maxPoints / 60000) * 60000);
        $sourceFilter = null === $source ? '' : ' AND r.source_package = :source';
        $parameters = ['user' => $userId, 'from' => $fromMs, 'to' => $toMs, 'bucket' => $bucketMs];
        if (null !== $source) {
            $parameters['source'] = $source;
        }
        // The same provider/time can be imported by two phones. Prefer the newest source version,
        // rather than giving duplicated samples more weight in the mean and count.
        $rows = $this->connection->fetchAllAssociative(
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
        $points = [];
        $total = 0;
        $last = null;
        foreach ($rows as $row) {
            $start = $fromMs + (int) $row['bucket'] * $bucketMs;
            $points[] = ['startMs' => $start, 'endMs' => min($toMs, $start + $bucketMs),
                'minimum' => (int) $row['minimum'], 'maximum' => (int) $row['maximum'],
                'average' => (float) $row['average'], 'count' => (int) $row['count'],
                'firstSampleMs' => (int) $row['first_ms'], 'lastSampleMs' => (int) $row['last_ms']];
            $total += (int) $row['count'];
            $last = (int) $row['last_ms'];
        }

        return ['fromMs' => $fromMs, 'toMs' => $toMs, 'bucketMs' => $bucketMs,
            'sourcePackage' => $source, 'totalSamples' => $total, 'lastSampleMs' => $last, 'points' => $points];
    }
}
