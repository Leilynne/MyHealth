<?php

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

final class MeasurementTimestampTest extends ApiTestCase
{
    #[DataProvider('measurements')]
    public function testTimestampsPreserveTheirInstantAcrossApiAndDatabase(
        string $path,
        string $table,
        string $column,
        string $field,
        array $input,
    ): void {
        $this->authenticateUsers();
        $userId = $this->connection->fetchOne('SELECT id FROM "user" WHERE email = ?', [$this->email]);
        if ('exercise-session' === $path) {
            $exerciseId = $this->connection->fetchOne(
                'INSERT INTO exercise (name, description, kcal_per_hour, system, user_id) VALUES (?, ?, ?, ?, ?) RETURNING id',
                ['Timestamp test', 'Timezone regression', 120, 'false', $userId],
            );
            $input['exerciseId'] = (int) $exerciseId;
        }

        $before = time();
        $created = $this->request('POST', '/api/'.$path, 201, $input, $this->token);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $created[$field]);
        $instant = new \DateTimeImmutable($created[$field]);
        self::assertGreaterThanOrEqual($before, $instant->getTimestamp());
        self::assertLessThanOrEqual(time(), $instant->getTimestamp());

        // Existing UTC records must retain their instant when hydrated from storage.
        $this->connection->update($table, [$column => '2026-12-04 22:58:33'], ['user_id' => $userId]);
        $collection = $this->request('GET', '/api/'.$path, 200, token: $this->token);
        self::assertCount(1, $collection['member']);
        $timestamp = $collection['member'][0][$field];
        self::assertSame('2026-12-04T22:58:33+00:00', $timestamp);
        self::assertSame(
            '2026-12-05 03:58:33',
            new \DateTimeImmutable($timestamp)->setTimezone(new \DateTimeZone('Asia/Yekaterinburg'))->format('Y-m-d H:i:s'),
        );
    }

    public static function measurements(): iterable
    {
        yield 'heart' => ['heart-parameters', 'heart_parameters', 'date', 'datetime', [
            'arm' => 'left', 'heartbeat' => 72, 'systola' => 120, 'diastola' => 80,
        ]];
        yield 'weight' => ['weight-parameters', 'weight_parameters', 'date', 'datetime', ['weight' => 72.5]];
        yield 'exercise' => ['exercise-session', 'exercise_session', 'performed_at', 'performedAt', ['duration' => 30]];
    }
}
