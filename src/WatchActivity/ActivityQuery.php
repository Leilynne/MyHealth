<?php

declare(strict_types=1);

namespace App\WatchActivity;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ActivityQuery
{
    /** Inclusive calendar dates, with real timezone/DST day boundaries. */
    public static function days(array $filters): array
    {
        $zone = $filters['timeZone'] ?? 'UTC';
        if (!is_string($zone) || !in_array(
            $zone,
            \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),
            true,
        )) {
            throw new BadRequestHttpException('Invalid timeZone.');
        }
        $tz = new \DateTimeZone($zone);
        $today = new \DateTimeImmutable('now', $tz)->format('Y-m-d');
        $dates = [];
        foreach (['dateFrom', 'dateTo'] as $key) {
            $raw = $filters[$key] ?? $today;
            $date = is_string($raw) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz) : false;
            if (!$date || $date->format('Y-m-d') !== $raw) {
                throw new BadRequestHttpException('Invalid '.$key.'.');
            }
            $dates[] = $date;
        }
        [$from, $to] = $dates;
        if ($from > $to || $from->diff($to)->days > 365) {
            throw new BadRequestHttpException('Choose up to 366 calendar days.');
        }

        return [$from, $to->modify('+1 day')];
    }

    public static function number(array $filters, string $key, int $default, int $max): int
    {
        $value = $filters[$key] ?? (string) $default;
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1 || (int) $value > $max) {
            throw new BadRequestHttpException('Invalid '.$key.'.');
        }

        return (int) $value;
    }
}
