<?php

declare(strict_types=1);

namespace App\WatchActivity;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ActivityImportValidator
{
    public function validate(string $installation, array $records): array
    {
        if (
            !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $installation)
            || !array_is_list($records)
            || count($records) < 1
            || count($records) > 1000
        ) {
            throw new BadRequestHttpException('Expected UUID v4 installationId and 1..1000 records.');
        }
        $seen = [];
        $result = [];
        foreach ($records as $r) {
            if (
                !is_array($r)
                || !is_string($r['recordId'] ?? null)
                || !preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $r['recordId'])
                || !in_array($r['kind'] ?? null, ['exercise', 'total'], true)
                || ($r['sourcePackage'] ?? null) !== 'com.fitbit.FitbitMobile'
            ) {
                throw new BadRequestHttpException('Invalid activity identity or source.');
            }
            $key = $r['kind'].':'.$r['recordId'];
            if (isset($seen[$key])) {
                throw new BadRequestHttpException('Duplicate operation.');
            }
            $seen[$key] = true;
            $sequence = $this->integer($r['sequence'] ?? null, 1, PHP_INT_MAX);
            $deleted = $r['deleted'] ?? false;
            if (!is_bool($deleted)) {
                throw new BadRequestHttpException('deleted must be boolean.');
            }
            $n = [
                'recordId' => $r['recordId'],
                'kind' => $r['kind'],
                'sourcePackage' => $r['sourcePackage'],
                'deleted' => $deleted,
            ];
            if (!$deleted) {
                $max = (time() + 86400) * 1000;
                $start = $this->integer($r['startMs'] ?? null, 946684800000, $max);
                $end = $this->integer($r['endMs'] ?? null, $start + 1, min($max, $start + 7 * 86400000));
                $n += [
                    'startMs' => $start,
                    'endMs' => $end,
                    'modifiedMs' => $this->integer($r['modifiedMs'] ?? null, 946684800000, $max),
                ];
                if ('exercise' === $r['kind']) {
                    $title = $r['title'] ?? null;
                    if (null !== $title && (!is_string($title) || strlen($title) > 255)) {
                        throw new BadRequestHttpException('Invalid title.');
                    }
                    if (isset($r['energyKcal'])) {
                        throw new BadRequestHttpException('Imported workouts must not contain calories.');
                    }
                    $n += [
                        'exerciseType' => $this->integer($r['exerciseType'] ?? null, 0, 10000),
                        'title' => $title,
                    ];
                } else {
                    $energy = $r['energyKcal'] ?? null;
                    if (
                        (!is_int($energy) && !is_float($energy))
                        || !is_finite((float) $energy)
                        || $energy < 0
                        || $energy > 100000
                    ) {
                        throw new BadRequestHttpException('Invalid energyKcal.');
                    }
                    $n['energyKcal'] = (float) $energy;
                }
            }
            $result[] = $n + [
                'sequence' => $sequence,
                'hash' => hash('sha256', json_encode($n, JSON_THROW_ON_ERROR)),
            ];
        }
        usort(
            $result,
            static fn (
                array $a,
                array $b,
            ): int => [$a['kind'], $a['recordId']] <=> [$b['kind'], $b['recordId']],
        );

        return $result;
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new BadRequestHttpException('Invalid integer field.');
        }

        return $value;
    }
}
