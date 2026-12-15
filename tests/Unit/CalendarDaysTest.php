<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\State\FoodIntake\FoodIntakeDateRange;
use App\Time\CalendarDays;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class CalendarDaysTest extends TestCase
{
    public function testTodayUsesViewingZoneAndAFrozenClock(): void
    {
        $clock = new MockClock('2026-12-14T21:00:00+00:00');
        $days = new CalendarDays($clock);
        self::assertSame('2026-12-15', $days->today('Asia/Yekaterinburg')->format('Y-m-d'));
        self::assertSame('2026-12-14', $days->today('America/Los_Angeles')->format('Y-m-d'));
        $food = new FoodIntakeDateRange($days);
        [$date] = $food->resolve(['timeZone' => 'Asia/Yekaterinburg']);
        self::assertSame('2026-12-15', $date->format('Y-m-d'));
        [$date] = $food->resolve(['date' => '1990-01-01', 'timeZone' => 'Pacific/Kiritimati']);
        self::assertSame('1990-01-01', $date->format('Y-m-d'));
        $clock->sleep(3 * 3600);
        self::assertSame('2026-12-15', $days->today()->format('Y-m-d'));
    }

    #[DataProvider('boundaries')]
    public function testCalendarBoundaries(string $date, string $zone, string $from, string $until, int $hours): void
    {
        $days = new CalendarDays(new MockClock('2026-12-14T21:00:00Z'));
        [$start, $end] = $days->utcBounds(['date' => $date, 'timeZone' => $zone]);
        self::assertSame($from, $start->format('Y-m-d H:i:s'));
        self::assertSame($until, $end->format('Y-m-d H:i:s'));
        self::assertSame($hours * 3600, $end->getTimestamp() - $start->getTimestamp());
    }

    public static function boundaries(): iterable
    {
        yield ['2026-12-15', 'Asia/Yekaterinburg', '2026-12-14 19:00:00', '2026-12-15 19:00:00', 24];
        yield ['2026-12-15', 'America/Los_Angeles', '2026-12-15 08:00:00', '2026-12-16 08:00:00', 24];
        yield ['2026-03-29', 'Europe/Berlin', '2026-03-28 23:00:00', '2026-03-29 22:00:00', 23];
        yield ['2026-10-25', 'Europe/Berlin', '2026-10-24 22:00:00', '2026-10-25 23:00:00', 25];
        yield ['2018-11-04', 'America/Sao_Paulo', '2018-11-04 03:00:00', '2018-11-05 02:00:00', 23];
        yield ['2024-02-29', 'UTC', '2024-02-29 00:00:00', '2024-03-01 00:00:00', 24];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidOrMixedQueriesFail(array $filters): void
    {
        $days = new CalendarDays(new MockClock('2026-12-15T00:00:00Z'));
        $this->expectException(BadRequestHttpException::class);
        $days->resolve($filters);
    }

    public static function invalidQueries(): iterable
    {
        yield [['date' => '2026-02-30']];
        yield [['date' => ['2026-12-15']]];
        yield [['date' => '0000-01-01']];
        yield [['timeZone' => '+05:00']];
        yield [['timeZone' => ['UTC']]];
        yield [['dateFrom' => '2026-12-15']];
        yield [['dateFrom' => '2026-12-15', 'dateTo' => '2026-12-14']];
        yield [['dateFrom' => '2026-01-01', 'dateTo' => '2027-01-02']];
        yield [['date' => '2026-12-15', 'dateFrom' => '2026-12-15', 'dateTo' => '2026-12-15']];
        yield [['period' => 'day']];
        yield [['datetimeFrom' => '2026-12-15T00:00:00Z']];
    }
}
