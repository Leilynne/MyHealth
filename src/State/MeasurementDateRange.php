<?php

declare(strict_types=1);

namespace App\State;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Exact UTC instants: inclusive lower bound and exclusive upper bound. */
final readonly class MeasurementDateRange
{
    /** @return array{?\DateTimeImmutable, ?\DateTimeImmutable} */
    public function resolve(array $filters): array
    {
        if (array_key_exists('period', $filters)) {
            throw new BadRequestHttpException('period has been removed; use datetimeFrom and datetimeTo.');
        }
        foreach (['date', 'dateFrom', 'dateTo', 'timeZone'] as $key) {
            if (array_key_exists($key, $filters)) {
                throw new BadRequestHttpException('Measurements accept datetimeFrom and datetimeTo, not calendar filters.');
            }
        }
        if (array_key_exists('datetimeFrom', $filters) || array_key_exists('datetimeTo', $filters)) {
            $from = self::parse($filters['datetimeFrom'] ?? null);
            $to = self::parse($filters['datetimeTo'] ?? null);
            if ($from >= $to) {
                throw new BadRequestHttpException('datetimeFrom must be earlier than datetimeTo.');
            }

            return [$from, $to];
        }

        return [null, null];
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
