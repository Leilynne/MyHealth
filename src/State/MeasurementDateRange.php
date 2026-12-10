<?php

declare(strict_types=1);

namespace App\State;

use App\Enum\PeriodEnum;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Exact UTC instants: inclusive lower bound and exclusive upper bound. */
final class MeasurementDateRange
{
    /** @return array{?\DateTimeImmutable, ?\DateTimeImmutable} */
    public static function resolve(array $filters, bool $calendarDay = false): array
    {
        if (array_key_exists('datetimeFrom', $filters) || array_key_exists('datetimeTo', $filters)) {
            if (array_key_exists('period', $filters)) {
                throw new BadRequestHttpException('Use period or datetimeFrom/datetimeTo separately.');
            }
            $from = self::parse($filters['datetimeFrom'] ?? null);
            $to = self::parse($filters['datetimeTo'] ?? null);
            if ($from >= $to) {
                throw new BadRequestHttpException('datetimeFrom must be earlier than datetimeTo.');
            }

            return [$from, $to];
        }

        $value = $filters['period'] ?? null;
        if (null === $value) {
            return [null, null];
        }
        if (!is_string($value) || null === ($period = PeriodEnum::tryFrom($value))) {
            throw new BadRequestHttpException('period must be day, week, or month.');
        }

        return [match ($period) {
            PeriodEnum::Day => new \DateTimeImmutable($calendarDay ? 'today' : '-1 day'),
            PeriodEnum::Week => new \DateTimeImmutable('-1 week'),
            PeriodEnum::Month => new \DateTimeImmutable('-1 month'),
        }, null];
    }

    private static function parse(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)$/D', $value)) {
            throw new BadRequestHttpException('Both datetimeFrom and datetimeTo must be RFC3339 timestamps with a timezone.');
        }
        $date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $errors && ($errors['warning_count'] || $errors['error_count']))) {
            throw new BadRequestHttpException('Invalid timestamp.');
        }

        return $date->setTimezone(new \DateTimeZone('UTC'));
    }
}
