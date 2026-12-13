<?php

declare(strict_types=1);

namespace App\WatchHeart;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ImportValidator
{
    public const int MAX_BODY_BYTES = 2097152;
    private const int MIN_TIME_MS = 946684800000;

    public function validate(array $body): array
    {
        $installation = $body['installationId'] ?? null;
        if (!\is_string($installation) || 1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $installation)) {
            throw new BadRequestHttpException('installationId must be a lowercase UUID v4.');
        }
        $records = $body['records'] ?? null;
        if (!\is_array($records) || !array_is_list($records) || [] === $records || \count($records) > 100) {
            throw new BadRequestHttpException('records must contain between 1 and 100 operations.');
        }
        $seen = [];
        $sampleCount = 0;
        $validated = [];
        foreach ($records as $record) {
            if (!\is_array($record)) {
                throw new BadRequestHttpException('Each operation must be an object.');
            }
            $id = $record['recordId'] ?? null;
            $source = $record['sourcePackage'] ?? null;
            if (!\is_string($id) || 1 !== preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $id) || isset($seen[$id])) {
                throw new BadRequestHttpException('recordId must be nonempty, valid and unique within the batch.');
            }
            $seen[$id] = true;
            if (!\is_string($source) || \strlen($source) > 255 || 1 !== preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+$/D', $source)) {
                throw new BadRequestHttpException('Invalid sourcePackage.');
            }
            $sequence = $this->integer($record['sequence'] ?? null, 1, PHP_INT_MAX, 'sequence');
            $deleted = $record['deleted'] ?? false;
            if (!\is_bool($deleted)) {
                throw new BadRequestHttpException('deleted must be boolean.');
            }
            $normalized = ['recordId' => $id, 'sourcePackage' => $source, 'deleted' => $deleted];
            if (!$deleted) {
                $ceiling = (time() + 86400) * 1000;
                $start = $this->integer($record['startMs'] ?? null, self::MIN_TIME_MS, $ceiling, 'startMs');
                $end = $this->integer($record['endMs'] ?? null, $start, min($ceiling, $start + 604800000), 'endMs');
                $modified = $this->integer($record['modifiedMs'] ?? null, self::MIN_TIME_MS, $ceiling, 'modifiedMs');
                $samples = $record['samples'] ?? null;
                if (!\is_array($samples) || !array_is_list($samples) || [] === $samples || \count($samples) > 5000) {
                    throw new BadRequestHttpException('Each record needs between 1 and 5000 samples.');
                }
                $sampleCount += \count($samples);
                if ($sampleCount > 10000) {
                    throw new BadRequestHttpException('At most 10000 samples are allowed per request.');
                }
                $cleanSamples = [];
                foreach ($samples as $sample) {
                    if (!\is_array($sample)) {
                        throw new BadRequestHttpException('Invalid heart-rate sample.');
                    }
                    $cleanSamples[] = [
                        'timeMs' => $this->integer($sample['timeMs'] ?? null, $start, $end, 'timeMs'),
                        'bpm' => $this->integer($sample['bpm'] ?? null, 1, 300, 'bpm'),
                    ];
                }
                usort($cleanSamples, static fn (array $a, array $b): int => [$a['timeMs'], $a['bpm']] <=> [$b['timeMs'], $b['bpm']]);
                $device = $record['device'] ?? null;
                if (null !== $device) {
                    if (!\is_array($device) || array_is_list($device)) {
                        throw new BadRequestHttpException('device must be an object or null.');
                    }
                    $device = [
                        'manufacturer' => $this->optionalText($device['manufacturer'] ?? null),
                        'model' => $this->optionalText($device['model'] ?? null),
                        'type' => isset($device['type']) ? $this->integer($device['type'], 0, 1000, 'device.type') : null,
                    ];
                }
                $normalized += ['startMs' => $start, 'endMs' => $end, 'modifiedMs' => $modified, 'device' => $device, 'samples' => $cleanSamples];
            }
            $validated[] = $normalized + ['sequence' => $sequence, 'hash' => hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR))];
        }
        // A consistent lock order avoids deadlocks between overlapping batches.
        usort($validated, static fn (array $a, array $b): int => strcmp($a['recordId'], $b['recordId']));

        return ['installationId' => $installation, 'records' => $validated];
    }

    private function integer(mixed $value, int $min, int $max, string $field): int
    {
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw new BadRequestHttpException('Invalid '.$field.'.');
        }

        return $value;
    }

    private function optionalText(mixed $value): ?string
    {
        if (null !== $value && (!\is_string($value) || \strlen($value) > 255)) {
            throw new BadRequestHttpException('Device text must contain at most 255 bytes.');
        }

        return $value;
    }
}
