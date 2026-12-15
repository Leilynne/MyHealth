<?php

declare(strict_types=1);

namespace App\State\FoodIntake;

use App\Time\CalendarDays;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Calendar dates are inclusive and are never converted between time zones. */
final readonly class FoodIntakeDateRange
{
    public function __construct(private CalendarDays $calendarDays)
    {
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} */
    public function resolve(array $filters): array
    {
        CalendarDays::timezone($filters['timeZone'] ?? 'UTC');
        if (array_key_exists('datetimeFrom', $filters) || array_key_exists('datetimeTo', $filters)) {
            throw new BadRequestHttpException('Food queries accept calendar dates only.');
        }
        $hasDate = array_key_exists('date', $filters);
        $hasRange = array_key_exists('dateFrom', $filters) || array_key_exists('dateTo', $filters);
        if (array_key_exists('period', $filters)) {
            throw new BadRequestHttpException('period has been removed; use date or dateFrom/dateTo.');
        }

        if ($hasDate && $hasRange) {
            throw new BadRequestHttpException('Use date or dateFrom/dateTo separately.');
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

        $today = $this->calendarDays->today($filters['timeZone'] ?? 'UTC');

        return [$today, $today];
    }

    public static function parse(mixed $value): \DateTimeImmutable
    {
        return CalendarDays::date($value);
    }
}
