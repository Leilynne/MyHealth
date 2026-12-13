<?php

declare(strict_types=1);

namespace App\WatchHeart;

use App\Repository\WatchHeartRecordRepository;
use App\Repository\WatchHeartSampleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final readonly class WatchHeartStorage
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private WatchHeartRecordRepository $records,
        private WatchHeartSampleRepository $samples,
    ) {
    }

    public function import(int $userId, array $batch): array
    {
        return $this->entityManager->wrapInTransaction(function () use ($userId, $batch): array {
            $acknowledged = [];
            $applied = 0;
            foreach ($batch['records'] as $record) {
                $stored = $this->records->lockForImport($userId, $batch['installationId'], $record['recordId'], $record['sourcePackage']);
                $acknowledged[] = ['recordId' => $record['recordId'], 'sequence' => $record['sequence']];
                if ($stored->getSequence() > $record['sequence']) {
                    continue;
                }
                if ($stored->getSequence() === $record['sequence']) {
                    if ($stored->getPayloadHash() !== $record['hash']) {
                        throw new ConflictHttpException('A sequence was reused with different content.');
                    }
                    continue;
                }
                $stored->applyImport($record);
                $this->samples->deleteForRecord($stored);
                if (!$record['deleted']) {
                    $this->samples->insertBatch($stored, $record['samples']);
                }
                ++$applied;
            }

            return ['installationId' => $batch['installationId'], 'acknowledged' => $acknowledged, 'applied' => $applied];
        });
    }

    public function summary(int $userId, int $fromMs, int $toMs, int $maxPoints, ?string $source): array
    {
        $bucketMs = max(60000, (int) ceil(($toMs - $fromMs) / $maxPoints / 60000) * 60000);
        $rows = $this->samples->summarize($userId, $fromMs, $toMs, $bucketMs, $source);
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
