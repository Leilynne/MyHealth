<?php

declare(strict_types=1);

namespace App\Tests\Functional;

final class WatchActivityTest extends ApiTestCase
{
    private const string INSTALLATION = 'd8f12268-34fc-4b5c-9446-38b7f285b7ce';
    private const int START = 1796688000000; // 2026-12-08 00:00 UTC

    private function record(string $kind, string $id = 'one', int $sequence = 1): array
    {
        return [
            'recordId' => $id,
            'kind' => $kind,
            'sequence' => $sequence,
            'sourcePackage' => 'com.fitbit.FitbitMobile',
            'startMs' => self::START,
            'endMs' => self::START + 3600000,
            'modifiedMs' => self::START + 3600000,
        ]
            + ('exercise' === $kind ? ['exerciseType' => 79, 'title' => 'Walking'] : ['energyKcal' => 100]);
    }

    private function upload(
        array $records,
        int $status = 200,
        string $installation = self::INSTALLATION,
    ): array {
        return $this->request(
            'POST',
            '/api/watch-activity/import',
            $status,
            ['installationId' => $installation, 'records' => $records],
            $this->token,
        );
    }

    private function diary(?string $token = null, string $extra = ''): array
    {
        return $this->request(
            'GET',
            '/api/activity-diary?dateFrom=2026-12-08&dateTo=2026-12-08&timeZone=UTC'.$extra,
            200,
            token: $token ?? $this->token,
        );
    }

    private function summary(string $extra = '', ?string $token = null): array
    {
        return $this->request(
            'GET',
            '/api/activity-summary?dateFrom=2026-12-08&dateTo=2026-12-08&timeZone=UTC'.$extra,
            200,
            token: $token ?? $this->token,
        );
    }

    public function testImportIsVersionedAtomicScopedAndWorkoutsNeverAcquireCalories(): void
    {
        $this->authenticateUsers();
        $exercise = $this->record('exercise');
        $energy = $this->record('total');
        self::assertSame(2, $this->upload([$exercise, $energy])['applied']);
        self::assertSame(0, $this->upload([$exercise, $energy])['applied']);
        $diary = $this->diary();
        self::assertSame(1, $diary['totalItems']);
        self::assertNull($diary['member'][0]['calories']);
        self::assertSame(3600, $diary['member'][0]['durationSeconds']);
        self::assertSame('watch', $diary['member'][0]['source']);
        self::assertSame(0, $this->diary($this->second['token'])['totalItems']);
        self::assertEquals(100, $this->summary()['days'][0]['watchTotalKcal']);
        self::assertNull($this->summary(token: $this->second['token'])['days'][0]['totalKcal']);
        self::assertStringContainsString('no-store', $this->responseHeaders['cache-control']);
        $updated = array_replace($energy, ['sequence' => 3, 'energyKcal' => 120]);
        $this->upload([$updated]);
        $this->upload([$energy]);
        self::assertEquals(120, $this->summary()['days'][0]['totalKcal']);
        $this->upload(
            [$this->record('exercise', 'aaa-new'), array_replace($updated, ['energyKcal' => 121])],
            409,
        );
        self::assertSame(1, $this->diary()['totalItems']);
        $this->upload([[
            'recordId' => 'one',
            'kind' => 'total',
            'sequence' => 4,
            'sourcePackage' => $energy['sourcePackage'],
            'deleted' => true,
        ]]);
        $this->upload([$updated]);
        self::assertNull($this->summary()['days'][0]['watchTotalKcal']);
        $this->upload([array_replace($exercise, ['energyKcal' => 30])], 400);
    }

    public function testDuplicatePhonesOverlapAndDeletedDiaryEntriesStayHidden(): void
    {
        $this->authenticateUsers();
        $exercise = $this->record('exercise');
        $energy = $this->record('total');
        $this->upload([$exercise, $energy]);
        $secondPhone = 'a8f12268-34fc-4b5c-9446-38b7f285b7ce';
        $this->upload([$exercise, $energy], installation: $secondPhone);
        self::assertSame(1, $this->diary()['totalItems']);
        self::assertEquals(100, $this->summary()['days'][0]['totalKcal']);
        $id = $this->diary()['member'][0]['id'];
        $this->request('DELETE', '/api/activity-diary/watch/'.$id, 404, token: $this->second['token']);
        $this->request('DELETE', '/api/activity-diary/watch/'.$id, 204, token: $this->token);
        self::assertSame(0, $this->diary()['totalItems']);
        $this->upload([array_replace($exercise, ['sequence' => 5])]);
        $this->upload([$exercise], installation: 'b8f12268-34fc-4b5c-9446-38b7f285b7ce');
        self::assertSame(0, $this->diary()['totalItems']);
        self::assertEquals(
            100,
            $this->summary()['days'][0]['totalKcal'],
            'Hiding a workout must not change provider energy.',
        );
        $overlap = array_replace(
            $energy,
            [
                'recordId' => 'overlap',
                'startMs' => self::START + 1800000,
                'endMs' => self::START + 5400000,
                'modifiedMs' => self::START + 7200000,
                'energyKcal' => 200,
            ],
        );
        $this->upload([$overlap]);
        self::assertEquals(250, $this->summary()['days'][0]['totalKcal']);
        self::assertSame(5400000, $this->summary()['days'][0]['watchCoveredMs']);
    }

    public function testCalendarBoundariesValidationAndMissingVersusZero(): void
    {
        $this->authenticateUsers();
        self::assertFalse($this->summary()['days'][0]['hasWatchData']);
        $r = array_replace(
            $this->record('total'),
            ['startMs' => self::START - 1800000, 'endMs' => self::START + 1800000],
        );
        $this->upload([$r]);
        self::assertEquals(50, $this->summary()['days'][0]['totalKcal']);
        self::assertEquals(100, $this->summary('&timeZone=Asia%2FYekaterinburg')['days'][0]['totalKcal']);
        $this->upload([array_replace($r, ['sequence' => 2, 'energyKcal' => 0])]);
        self::assertEquals(0, $this->summary()['days'][0]['watchTotalKcal']);
        self::assertTrue($this->summary()['days'][0]['hasWatchData']);
        foreach ([
            '?dateFrom=invalid',
            '?timeZone=bad',
            '?dateFrom=2026-12-09&dateTo=2026-12-08',
            '?dateFrom=2025-01-01&dateTo=2026-12-08',
            '?page=0',
        ] as $query) {
            $this->request('GET', '/api/activity-diary'.$query, 400, token: $this->token);
        }
        $this->request('GET', '/api/activity-diary', 401);
        $this->request('GET', '/api/activity-summary', 401);
    }

    public function testManualAndWatchDiaryPaginationTotalsAndDeletion(): void
    {
        $this->authenticateUsers();
        $exercise = $this->request(
            'POST',
            '/api/exercise',
            201,
            ['name' => 'Manual run', 'description' => 'Test', 'kcalPerHour' => 120],
            $this->token,
        );
        $this->request(
            'POST',
            '/api/exercise-session',
            201,
            ['exerciseId' => $exercise['id'], 'duration' => 30],
            $this->token,
        );
        $this->connection->executeStatement('UPDATE exercise_session SET performed_at = ?', ['2026-12-08 00:10:00']);
        $this->upload([$this->record('exercise'), $this->record('total')]);
        $first = $this->diary(extra: '&itemsPerPage=1');
        $second = $this->diary(extra: '&itemsPerPage=1&page=2');
        self::assertSame(2, $first['totalItems']);
        self::assertCount(1, $first['member']);
        self::assertCount(1, $second['member']);
        self::assertSame('manual', $first['member'][0]['source']);
        self::assertSame('watch', $second['member'][0]['source']);
        self::assertEquals(60, $first['member'][0]['calories']);
        self::assertNull($second['member'][0]['calories']);
        self::assertEquals(160, $this->summary()['days'][0]['totalKcal']);
        $id = $first['member'][0]['id'];
        $this->connection->executeStatement('UPDATE exercise_session SET performed_at = ?', ['2026-12-07 20:10:00']);
        $local = $this->summary('&timeZone=Asia%2FYekaterinburg');
        self::assertEquals(
            60,
            $local['days'][0]['manualKcal'],
            'Calendar bounds must be converted to UTC before querying manual timestamps.',
        );
        self::assertSame(2, $this->diary(extra: '&timeZone=Asia%2FYekaterinburg')['totalItems']);

        $this->request('DELETE', '/api/activity-diary/manual/'.$id, 404, token: $this->second['token']);
        $this->request('DELETE', '/api/activity-diary/manual/'.$id, 204, token: $this->token);
        self::assertEquals(100, $this->summary()['days'][0]['totalKcal']);
        self::assertSame(1, $this->diary()['totalItems']);
    }

    public function testDstDaysBodyLimitAndBatchBounds(): void
    {
        $this->authenticateUsers();
        foreach (['2026-03-29' => 23, '2026-10-25' => 25] as $date => $hours) {
            $body = $this->request(
                'GET',
                '/api/activity-summary?dateFrom='.$date.'&dateTo='.$date.'&timeZone=Europe%2FBerlin',
                200,
                token: $this->token,
            );
            self::assertSame($hours * 3600000, $body['days'][0]['dayMs']);
        }
        $records = [];
        for ($i = 0; $i < 1000; ++$i) {
            $records[] = array_replace(
                $this->record('total', 'minute-'.$i),
                [
                    'startMs' => self::START + $i * 60000,
                    'endMs' => self::START + ($i + 1) * 60000,
                    'modifiedMs' => self::START + 86400000,
                    'energyKcal' => 1.5,
                ],
            );
        }
        self::assertSame(1000, $this->upload($records)['applied']);
        self::assertEquals(1500, $this->summary()['days'][0]['totalKcal']);
        $this->upload(array_fill(0, 1001, $this->record('total')), 400);
        $this->upload([array_replace($this->record('total'), ['energyKcal' => -1])], 400);
        $this->request(
            'POST',
            '/api/watch-activity/import',
            413,
            [
                'installationId' => self::INSTALLATION,
                'records' => [$this->record('total')],
                'oversized' => str_repeat('x', 2097152),
            ],
            $this->token,
        );
    }
}
