<?php

declare(strict_types=1);

namespace App\WatchActivity;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class ActivityQuery
{
    public static function number(array $filters, string $key, int $default, int $max): int
    {
        $value = $filters[$key] ?? (string) $default;
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1 || (int) $value > $max) {
            throw new BadRequestHttpException('Invalid '.$key.'.');
        }

        return (int) $value;
    }
}
