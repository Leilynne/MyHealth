<?php

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

final class MeasurementDiaryTest extends ApiTestCase
{
    #[DataProvider('diaries')]
    public function testDeleteOnlyOwnMeasurement(string $path, array $input): void
    {
        $this->authenticateUsers();
        $first = $this->request('POST', '/api/'.$path, 201, $input, $this->token);
        $keep = $this->request('POST', '/api/'.$path, 201, $input, $this->token);
        $other = $this->request('POST', '/api/'.$path, 201, $input, $this->second['token']);
        self::assertIsInt($first['id']);
        self::assertNotSame($first['id'], $keep['id']);
        $collection = $this->request('GET', '/api/'.$path, 200, token: $this->token);
        self::assertEqualsCanonicalizing([$first['id'], $keep['id']], array_column($collection['member'], 'id'));

        $this->request('DELETE', '/api/'.$path.'/'.$first['id'], 401);
        $this->request('DELETE', '/api/'.$path.'/'.$first['id'], 404, token: $this->second['token']);
        $this->request('DELETE', '/api/'.$path.'/'.$other['id'], 404, token: $this->token);
        $this->request('DELETE', '/api/'.$path.'/2147483647', 404, token: $this->token);
        $this->request('DELETE', '/api/'.$path.'/'.$first['id'], 204, token: $this->token);
        $this->request('DELETE', '/api/'.$path.'/'.$first['id'], 404, token: $this->token);
        $collection = $this->request('GET', '/api/'.$path, 200, token: $this->token);
        self::assertSame(1, $collection['totalItems']);
        self::assertSame([$keep['id']], array_column($collection['member'], 'id'));
        $isolated = $this->request('GET', '/api/'.$path, 200, token: $this->second['token']);
        self::assertSame([$other['id']], array_column($isolated['member'], 'id'));
    }

    public static function diaries(): iterable
    {
        yield 'heart' => ['heart-parameters', ['arm' => 'left', 'heartbeat' => 72, 'systola' => 120, 'diastola' => 80]];
        yield 'weight' => ['weight-parameters', ['weight' => 72.5]];
    }

    #[DataProvider('timedCollections')]
    public function testExactDateRangeFiltersBeforePagination(string $path, string $table, string $column): void
    {
        $this->authenticateUsers();
        $userId = $this->connection->fetchOne('SELECT id FROM "user" WHERE email = ?', [$this->email]);
        $row = match ($path) {
            'heart-parameters' => ['arm' => 'left', 'heart_beat' => 72, 'systola' => 120, 'diastola' => 80],
            'weight-parameters' => ['real_weight' => 72.5],
            default => ['duration' => 30, 'exercise_id' => $this->connection->fetchOne(
                'INSERT INTO exercise (name, description, kcal_per_hour, system, user_id) VALUES (?, ?, ?, ?, ?) RETURNING id',
                ['Range test', 'Range', 120, 'false', $userId],
            )],
        };
        foreach (['2024-02-28 18:59:59', '2024-02-28 19:00:00', '2024-02-29 18:59:59', '2024-02-29 19:00:00'] as $time) {
            $this->connection->insert($table, $row + [$column => $time, 'user_id' => $userId]);
        }
        // Local leap day in UTC+05:00, including the start and excluding the next midnight.
        $query = http_build_query(['datetimeFrom' => '2024-02-29T00:00:00+05:00', 'datetimeTo' => '2024-03-01T00:00:00+05:00', 'itemsPerPage' => 1]);
        $first = $this->request('GET', '/api/'.$path.'?'.$query, 200, token: $this->token);
        self::assertSame(2, $first['totalItems']);
        self::assertCount(1, $first['member']);
        $field = 'exercise-session' === $path ? 'performedAt' : 'datetime';
        self::assertSame('2024-02-29T18:59:59+00:00', $first['member'][0][$field]);
        $second = $this->request('GET', $first['view']['next'], 200, token: $this->token);
        self::assertSame(2, $second['totalItems']);
        self::assertSame('2024-02-28T19:00:00+00:00', $second['member'][0][$field]);
        $other = $this->request('GET', '/api/'.$path.'?'.$query, 200, token: $this->second['token']);
        self::assertSame(0, $other['totalItems']);

        foreach ([
            ['datetimeFrom' => '2024-02-29T00:00:00Z'],
            ['datetimeTo' => '2024-03-01T00:00:00Z'],
            ['datetimeFrom' => '2024-02-29T00:00:00', 'datetimeTo' => '2024-03-01T00:00:00Z'],
            ['datetimeFrom' => '2024-02-30T00:00:00Z', 'datetimeTo' => '2024-03-01T00:00:00Z'],
            ['datetimeFrom' => '2024-02-29T24:00:00Z', 'datetimeTo' => '2024-03-01T00:00:00Z'],
            ['datetimeFrom' => '2024-03-01T00:00:00Z', 'datetimeTo' => '2024-03-01T00:00:00Z'],
            ['datetimeFrom' => '2024-03-02T00:00:00Z', 'datetimeTo' => '2024-03-01T00:00:00Z'],
            ['datetimeFrom' => ['2024-02-29T00:00:00Z'], 'datetimeTo' => '2024-03-01T00:00:00Z'],
            ['datetimeFrom' => '2024-02-29T00:00:00Z', 'datetimeTo' => '2024-03-01T00:00:00Z', 'period' => 'day'],
        ] as $filters) {
            $this->request('GET', '/api/'.$path.'?'.http_build_query($filters), 400, token: $this->token);
        }
    }

    public static function timedCollections(): iterable
    {
        yield 'heart' => ['heart-parameters', 'heart_parameters', 'date'];
        yield 'weight' => ['weight-parameters', 'weight_parameters', 'date'];
        yield 'exercise' => ['exercise-session', 'exercise_session', 'performed_at'];
    }

    public function testIntegerOverflowIsAValidationError(): void
    {
        $this->authenticateUsers();
        $heart = ['arm' => 'left', 'heartbeat' => 72, 'systola' => 120, 'diastola' => 80];
        foreach (['heartbeat', 'systola', 'diastola'] as $field) {
            $this->request('POST', '/api/heart-parameters', 422, array_replace($heart, [$field => 2147483648]), $this->token);
        }
        $this->request('POST', '/api/exercise', 422, ['name' => 'Overflow', 'description' => 'Test', 'kcalPerHour' => 2147483648], $this->token);
        $exercise = $this->request('POST', '/api/exercise', 201, ['name' => 'Overflow', 'description' => 'Test', 'kcalPerHour' => 120], $this->token);
        $this->request('POST', '/api/exercise-session', 422, ['exerciseId' => $exercise['id'], 'duration' => 2147483648], $this->token);
        $this->request('POST', '/api/food-intake', 422, ['foodId' => 1, 'type' => 'breakfast', 'amount' => 2147483648], $this->token);
        $this->request('POST', '/api/register', 422, array_replace($this->profile, ['email' => 'overflow@example.com', 'height' => 2147483648]));
        $brandId = $this->connection->fetchOne('INSERT INTO brand (name) VALUES (?) RETURNING id', ['Overflow brand']);
        $categoryId = $this->connection->fetchOne('INSERT INTO category (name) VALUES (?) RETURNING id', ['Overflow category']);
        $this->request('POST', '/api/food', 422, [
            'name' => 'Overflow', 'description' => 'Test', 'calories' => 2147483648,
            'proteins' => 1, 'fats' => 1, 'carbohydrates' => 1,
            'brandId' => (int) $brandId, 'categoryId' => (int) $categoryId,
        ], $this->token);
    }
}
