<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\State\MeasurementDateRange;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class MeasurementDateRangeTest extends TestCase
{
    public function testExplicitRangesNormalizeOffsets(): void
    {
        $ranges = new MeasurementDateRange();
        self::assertSame([null, null], $ranges->resolve([]));
        [$from, $until] = $ranges->resolve(['datetimeFrom' => '2026-12-15T00:00:00+05:00', 'datetimeTo' => '2026-12-16T00:00:00+05:00']);
        self::assertSame('2026-12-14 19:00:00', $from->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-15 19:00:00', $until->format('Y-m-d H:i:s'));
    }

    public function testCalendarFiltersCannotSilentlyTurnIntoUnboundedHistory(): void
    {
        $this->expectException(BadRequestHttpException::class);
        new MeasurementDateRange()->resolve(['date' => '2026-12-15']);
    }
}
