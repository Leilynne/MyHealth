<?php

declare(strict_types=1);

namespace App\State\FoodIntake;

use App\Enum\PeriodEnum;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Calendar dates are inclusive and are never converted between time zones. */
final class FoodIntakeDateRange
{
    /** @return array{\DateTimeImmutable, \DateTimeImmutable} */
    public static function resolve(array $filters, bool $allowPeriod = false): array
    {
        $hasDate = array_key_exists('date', $filters);
        $hasRange = array_key_exists('dateFrom', $filters) || array_key_exists('dateTo', $filters);
        $hasPeriod = array_key_exists('period', $filters);

        if (($hasDate && $hasRange) || ($hasPeriod && ($hasDate || $hasRange))) {
            throw new BadRequestHttpException('Use date, dateFrom/dateTo, or period separately.');
        }

        if ($hasDate) {
            $date = self::parse($filters['date']);

            return [$date, $date];
        }

        if ($hasRange) {
            if (!array_key_exists('dateFrom', $filters) || !array_key_exists('dateTo', $filters)) {
                throw new BadRequestHttpException('dateFrom and dateTo must be provided together.');
            }
            $from = self::parse($filters['dateFrom']);
            $to = self::parse($filters['dateTo']);
            if ($from > $to) {
                throw new BadRequestHttpException('dateFrom must not be later than dateTo.');
            }

            return [$from, $to];
        }

        $today = new \DateTimeImmutable('today');
        if ($hasPeriod) {
            if (!$allowPeriod || !is_string($filters['period']) || null === ($period = PeriodEnum::tryFrom($filters['period']))) {
                throw new BadRequestHttpException('period must be day, week, or month.');
            }
            // Preserve the legacy rolling period start; always bound the end as well.
            $from = match ($period) {
                PeriodEnum::Day => $today,
                PeriodEnum::Week => new \DateTimeImmutable('-1 week'),
                PeriodEnum::Month => new \DateTimeImmutable('-1 month'),
            };

            return [$from, $today];
        }

        return [$today, $today];
    }

    public static function parse(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            throw new BadRequestHttpException('Dates must use the YYYY-MM-DD format.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new BadRequestHttpException('Invalid calendar date.');
        }

        return $date;
    }
}
