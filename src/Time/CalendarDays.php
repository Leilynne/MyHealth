<?php

declare(strict_types=1);

namespace App\Time;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** Calendar dates in a viewing timezone; timestamp queries use [from, until). */
final readonly class CalendarDays
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public static function timezone(mixed $value = 'UTC'): \DateTimeZone
    {
        if (!is_string($value) || !in_array($value, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new BadRequestHttpException('Invalid timeZone; use an IANA timezone.');
        }

        return new \DateTimeZone($value);
    }

    public static function date(mixed $value, ?\DateTimeZone $zone = null): \DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            throw new BadRequestHttpException('Dates must use the YYYY-MM-DD format.');
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone ?? new \DateTimeZone('UTC'));
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new BadRequestHttpException('Invalid calendar date.');
        }

        return $date;
    }

    public function today(mixed $timeZone = 'UTC'): \DateTimeImmutable
    {
        return self::date($this->clock->now()->setTimezone(self::timezone($timeZone))->format('Y-m-d'));
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} Local start, exclusive end. */
    public function resolve(array $filters): array
    {
        $zone = self::timezone($filters['timeZone'] ?? 'UTC');
        if (array_key_exists('period', $filters)) {
            throw new BadRequestHttpException('period has been removed; use date or dateFrom/dateTo and timeZone.');
        }
        if (array_key_exists('datetimeFrom', $filters) || array_key_exists('datetimeTo', $filters)) {
            throw new BadRequestHttpException('Calendar queries accept date or dateFrom/dateTo and timeZone.');
        }
        $hasDate = array_key_exists('date', $filters);
        $hasRange = array_key_exists('dateFrom', $filters) || array_key_exists('dateTo', $filters);
        if ($hasDate && $hasRange) {
            throw new BadRequestHttpException('Use date or dateFrom/dateTo separately.');
        }
        if ($hasRange && (!array_key_exists('dateFrom', $filters) || !array_key_exists('dateTo', $filters))) {
            throw new BadRequestHttpException('dateFrom and dateTo must be provided together.');
        }
        // Read the clock once, so a request cannot straddle two different todays.
        $today = $this->clock->now()->setTimezone($zone)->format('Y-m-d');
        $from = self::date($hasRange ? $filters['dateFrom'] : ($hasDate ? $filters['date'] : $today), $zone);
        $to = self::date($hasRange ? $filters['dateTo'] : ($hasDate ? $filters['date'] : $today), $zone);
        if ($from > $to || $from->diff($to)->days > 365) {
            throw new BadRequestHttpException('Choose up to 366 calendar days in ascending order.');
        }

        return [$from, self::next($to)];
    }

    public static function next(\DateTimeImmutable $day): \DateTimeImmutable
    {
        return $day->modify('+1 day')->setTime(0, 0);
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} UTC start, exclusive end. */
    public function utcBounds(array $filters): array
    {
        [$from, $until] = $this->resolve($filters);
        $utc = new \DateTimeZone('UTC');

        return [$from->setTimezone($utc), $until->setTimezone($utc)];
    }
}
