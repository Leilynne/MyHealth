<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

final class CalendarDayTotalsTest extends ApiTestCase
{
    #[DataProvider('days')]
    public function testListsAndTotalsShareExactLocalDay(string $date, string $zone): void
    {
        $this->authenticateUsers();
        $userId = $this->staleUser->getId();
        $exerciseId = $this->connection->fetchOne(
            'INSERT INTO exercise (name, description, kcal_per_hour, system, user_id) VALUES (?, ?, ?, ?, ?) RETURNING id',
            ['Boundaries', 'Calendar day regression', 123, 'false', $userId],
        );
        $from = new \DateTimeImmutable($date, new \DateTimeZone($zone));
        $until = $from->modify('+1 day');
        foreach ([$from->modify('-1 second'), $from, $until->modify('-1 second'), $until] as $instant) {
            $this->connection->insert('exercise_session', [
                'user_id' => $userId, 'exercise_id' => $exerciseId, 'duration' => 31,
                'performed_at' => $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ]);
        }
        $filters = http_build_query(['date' => $date, 'timeZone' => $zone]);
        $total = $this->request('GET', '/api/exercise-session/today-total?'.$filters, 200, token: $this->token);
        self::assertSame(127, $total['totalTodayKcal']);
        $summary = $this->request('GET', '/api/activity-summary?'.$filters, 200, token: $this->token);
        self::assertEqualsWithDelta(127.1, $summary['days'][0]['manualKcal'], 0.00001);
        // Keep the integer legacy response contract; boundaries and underlying totals agree.
        self::assertSame($total['totalTodayKcal'], (int) $summary['days'][0]['manualKcal']);
        self::assertEquals(($until->getTimestamp() - $from->getTimestamp()) * 1000, $summary['days'][0]['dayMs']);
        $diary = $this->request('GET', '/api/activity-diary?'.$filters, 200, token: $this->token);
        self::assertSame(2, $diary['totalItems']);
        $range = http_build_query(['datetimeFrom' => $from->format(DATE_RFC3339), 'datetimeTo' => $until->format(DATE_RFC3339)]);
        $list = $this->request('GET', '/api/exercise-session?'.$range, 200, token: $this->token);
        self::assertSame(2, $list['totalItems']);
        self::assertEquals(0, $this->request('GET', '/api/exercise-session/today-total?'.$filters, 200, token: $this->second['token'])['totalTodayKcal']);
        $next = $this->request('GET', '/api/activity-diary?'.http_build_query(['date' => $until->format('Y-m-d'), 'timeZone' => $zone]), 200, token: $this->token);
        self::assertSame(1, $next['totalItems']);
        self::assertSame([], array_intersect(array_column($diary['member'], 'id'), array_column($next['member'], 'id')));
    }

    public static function days(): iterable
    {
        yield ['2026-12-15', 'Asia/Yekaterinburg'];
        yield ['2026-12-15', 'America/Los_Angeles'];
        yield ['2026-03-29', 'Europe/Berlin'];
        yield ['2026-10-25', 'Europe/Berlin'];
    }

    public function testRemovedPeriodIsRejectedRatherThanIgnored(): void
    {
        $this->authenticateUsers();
        foreach (['period=day', 'period=week', 'period=month', 'period=', 'period=unknown', 'period%5B%5D=day'] as $query) {
            foreach (['heart-parameters', 'weight-parameters', 'exercise-session', 'exercise-session/today-total', 'food-intake', 'food-intake/nutrients', 'food-intake/total-calories', 'activity-summary', 'activity-diary'] as $path) {
                $this->request('GET', '/api/'.$path.'?'.$query, 400, token: $this->token);
            }
        }
    }

    public function testMalformedAndMixedCalendarFiltersReturn400(): void
    {
        $this->authenticateUsers();
        foreach (['date=2026-02-30', 'timeZone=wrong', 'date=2026-12-15&period=day', 'dateFrom=2026-12-15'] as $filters) {
            foreach (['exercise-session/today-total', 'activity-summary', 'activity-diary'] as $path) {
                $this->request('GET', '/api/'.$path.'?'.$filters, 400, token: $this->token);
            }
        }
    }
}
