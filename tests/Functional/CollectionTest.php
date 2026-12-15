<?php

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

final class CollectionTest extends ApiTestCase
{
    public function testNutrientsValidationAndFractionalTotals(): void
    {
        $this->authenticateUsers();
        $userId = $this->connection->fetchOne('SELECT id FROM "user" WHERE email = ?', [$this->email]);
        $brandId = $this->connection->fetchOne('INSERT INTO brand (name) VALUES (?) RETURNING id', ['Smoke brand']);
        $categoryId = $this->connection->fetchOne('INSERT INTO category (name) VALUES (?) RETURNING id', ['Smoke category']);
        $foodInput = [
            'name' => 'Fractional food', 'description' => 'Smoke test',
            'proteins' => 0.5, 'fats' => 0, 'carbohydrates' => 0,
            'calories' => 2, 'brandId' => (int) $brandId, 'categoryId' => (int) $categoryId,
        ];
        $food = $this->request('POST', '/api/food', 201, $foodInput, $this->token);
        self::assertTrue(0.5 === $food['proteins'] && 0.0 === (float) $food['fats'] && 0.0 === (float) $food['carbohydrates'], 'Fractional and zero nutrients must round-trip');
        $storedFood = $this->request('GET', '/api/food/'.$food['id'], 200, token: $this->token);
        self::assertSame(0.5, $storedFood['proteins'], 'Fractional nutrients must survive database hydration');
        foreach (['proteins', 'fats', 'carbohydrates'] as $nutrient) {
            $this->request('POST', '/api/food', 201, array_replace($foodInput, [$nutrient => 0]), $this->token);
            $this->request('POST', '/api/food', 422, array_replace($foodInput, [$nutrient => -0.5]), $this->token);
            $missing = $foodInput;
            unset($missing[$nutrient]);
            $this->request('POST', '/api/food', 422, $missing, $this->token);
        }
        $this->request('POST', '/api/weight-parameters', 422, ['weight' => 0], $this->token);
        $this->request('POST', '/api/food-intake', 201, ['foodId' => $food['id'], 'amount' => 100, 'type' => 'breakfast'], $this->token);
        $nutrients = $this->request('GET', '/api/food-intake/nutrients?date='.date('Y-m-d'), 200, token: $this->token);
        self::assertSame(0.5, $nutrients['totalProteins'], 'Nutrient totals must preserve fractions');
        self::assertSame(0.0, (float) $nutrients['totalFats'], 'Zero nutrients must remain zero in totals');
    }

    #[DataProvider('collections')]
    public function testCollectionPagination(string $path): void
    {
        $this->prepareCollections();
        $first = $this->request('GET', '/api/'.$path, 200, token: $this->token);
        self::assertCount(30, $first['member'], $path.': default page must contain 30 items');
        self::assertTrue($first['totalItems'] >= 105 && isset($first['view']['next']), $path.': pagination must expose total and next page');
        $next = $this->request('GET', $first['view']['next'], 200, token: $this->token);
        self::assertCount(30, $next['member'], $path.': next page must contain 30 items');
        self::assertSame([], array_intersect(array_map(serialize(...), $first['member']), array_map(serialize(...), $next['member'])), $path.': pages must not overlap');
        $small = $this->request('GET', '/api/'.$path.'?itemsPerPage=7', 200, token: $this->token);
        self::assertCount(7, $small['member'], $path.': client may request a smaller page');
        $large = $this->request('GET', '/api/'.$path.'?itemsPerPage=1000', 200, token: $this->token);
        self::assertCount(100, $large['member'], $path.': page size must be capped at 100');
        $disabled = $this->request('GET', '/api/'.$path.'?pagination=false', 200, token: $this->token);
        self::assertCount(30, $disabled['member'], $path.': client cannot disable pagination');
        $empty = $this->request('GET', '/api/'.$path.'?page=999', 200, token: $this->token);
        self::assertSame([], $empty['member'], $path.': a page beyond the end must be empty');
        $this->request('GET', '/api/'.$path.'?page=0', 400, token: $this->token);
    }

    public function testFiltersAndUserIsolation(): void
    {
        $this->prepareCollections();
        $range = http_build_query(['datetimeFrom' => new \DateTimeImmutable('-1 day')->format(DATE_RFC3339), 'datetimeTo' => new \DateTimeImmutable('+1 second')->format(DATE_RFC3339)]);
        $recentWeights = $this->request('GET', '/api/weight-parameters?'.$range, 200, token: $this->token);
        self::assertTrue(1 === $recentWeights['totalItems'] && 72.5 === $recentWeights['member'][0]['weight'], 'Explicit datetime filters must apply before pagination');
        $storedWeights = $this->request('GET', '/api/weight-parameters?page=2', 200, token: $this->token);
        self::assertNotSame(0.0, fmod((float) $storedWeights['member'][0]['weight'], 1), 'Fractional weights must survive database hydration');
        $filteredFoods = $this->request('GET', '/api/food?name=Fractional', 200, token: $this->token);
        self::assertSame(4, $filteredFoods['totalItems'], 'Name filters must apply before pagination');
        foreach (['weight-parameters', 'heart-parameters', 'food', 'exercise', 'exercise-session', 'medication-schedule', 'food-intake'] as $path) {
            $isolated = $this->request('GET', '/api/'.$path, 200, token: $this->second['token']);
            self::assertTrue(0 === $isolated['totalItems'] && [] === $isolated['member'], $path.': counts and pages must be isolated between users');
        }
    }

    public function testDailyTotalsIncludeEveryPage(): void
    {
        $userId = $this->prepareCollections();
        // Daily totals must include all sessions, even when there are more than one page.
        $this->connection->executeStatement('UPDATE exercise_session SET performed_at = CURRENT_TIMESTAMP WHERE user_id = ?', [$userId]);
        $exerciseTotals = $this->request('GET', '/api/exercise-session/today-total', 200, token: $this->token);
        self::assertSame((int) (array_sum(range(1, 105)) * 2), $exerciseTotals['totalTodayKcal'], 'Daily totals must not be limited to one page');
        $nutrients = $this->request('GET', '/api/food-intake/nutrients', 200, token: $this->token);
        $amount = array_sum(range(100, 204));
        self::assertSame((int) ($amount * 2 / 100), $nutrients['totalCalories']);
        self::assertEqualsWithDelta($amount * 0.5 / 100, $nutrients['totalProteins'], 0.00001);
        $calories = $this->request('GET', '/api/food-intake/total-calories', 200, token: $this->token);
        self::assertSame($nutrients['totalCalories'], $calories['totalCalories']);
    }

    public function testExerciseTotalsRetainFractionsUntilTheFinalSum(): void
    {
        $this->authenticateUsers();
        $exercise = $this->request('POST', '/api/exercise', 201, [
            'name' => 'Fractional calories', 'description' => '20 kcal per hour', 'kcalPerHour' => 20,
        ], $this->token);
        for ($i = 0; $i < 3; ++$i) {
            $this->request('POST', '/api/exercise-session', 201, ['exerciseId' => $exercise['id'], 'duration' => 1], $this->token);
        }
        $totals = $this->request('GET', '/api/exercise-session/today-total', 200, token: $this->token);
        self::assertSame(1, $totals['totalTodayKcal']);
        $other = $this->request('GET', '/api/exercise-session/today-total', 200, token: $this->second['token']);
        self::assertSame(0, $other['totalTodayKcal']);
    }

    public static function collections(): iterable
    {
        foreach (['weight-parameters', 'heart-parameters', 'food', 'exercise', 'exercise-session', 'medicine', 'medication-schedule', 'food-intake', 'brand', 'category'] as $path) {
            yield $path => [$path];
        }
    }

    private function prepareCollections(): int
    {
        $this->authenticateUsers();
        $this->request('POST', '/api/weight-parameters', 201, ['weight' => 72.5], $this->token);
        $userId = $this->connection->fetchOne('SELECT id FROM "user" WHERE email = ?', [$this->email]);
        $brandId = $this->connection->fetchOne('INSERT INTO brand (name) VALUES (?) RETURNING id', ['Smoke brand']);
        $categoryId = $this->connection->fetchOne('INSERT INTO category (name) VALUES (?) RETURNING id', ['Smoke category']);
        $foodInput = [
            'name' => 'Fractional food', 'description' => 'Smoke test',
            'proteins' => 0.5, 'fats' => 0, 'carbohydrates' => 0,
            'calories' => 2, 'brandId' => (int) $brandId, 'categoryId' => (int) $categoryId,
        ];
        $food = $this->request('POST', '/api/food', 201, $foodInput, $this->token);
        foreach (['proteins', 'fats', 'carbohydrates'] as $nutrient) {
            $this->request('POST', '/api/food', 201, array_replace($foodInput, [$nutrient => 0]), $this->token);
        }

        // Identical dates/names exercise the ID tie-breaker in each collection's ordering.
        $exerciseId = $this->connection->fetchOne('INSERT INTO exercise (name, description, kcal_per_hour, system, user_id) VALUES (?, ?, ?, ?, ?) RETURNING id', ['Smoke exercise', 'Smoke', 120, 'false', $userId]);
        $medicineId = $this->connection->fetchOne('INSERT INTO medicine (name, dose, description) VALUES (?, ?, ?) RETURNING id', ['Smoke medicine', 1, 'Smoke']);
        for ($i = 0; $i < 105; ++$i) {
            $this->connection->insert('brand', ['name' => 'Paged brand']);
            $this->connection->insert('category', ['name' => 'Paged category']);
            $this->connection->insert('food_intake', ['food_id' => $food['id'], 'amount' => 100 + $i, 'type' => 'breakfast', 'date' => date('Y-m-d'), 'user_id' => $userId]);
            $this->connection->insert('weight_parameters', ['real_weight' => 70 + $i / 10, 'date' => '2020-01-01 00:00:00', 'user_id' => $userId]);
            $this->connection->insert('heart_parameters', ['arm' => 'left', 'heart_beat' => 60 + $i, 'systola' => 120, 'diastola' => 80, 'date' => '2020-01-01 00:00:00', 'user_id' => $userId]);
            $this->connection->insert('food', ['name' => 'Paged food', 'description' => 'Smoke', 'proteins' => 0.5, 'fats' => 0, 'carbohydrates' => 0, 'calories' => 2, 'system' => 'false', 'brand_id' => $brandId, 'category_id' => $categoryId, 'user_id' => $userId]);
            $this->connection->insert('exercise', ['name' => 'Paged exercise', 'description' => 'Smoke', 'kcal_per_hour' => 120, 'system' => 'false', 'user_id' => $userId]);
            $this->connection->insert('exercise_session', ['duration' => $i + 1, 'performed_at' => '2020-01-01 00:00:00', 'exercise_id' => $exerciseId, 'user_id' => $userId]);
            $this->connection->insert('medicine', ['name' => 'Paged medicine', 'dose' => $i + 1, 'description' => 'Smoke']);
            $this->connection->insert('medication_schedule', ['time_of_day' => 'morning', 'medicine_id' => $medicineId, 'user_id' => $userId]);
        }

        return (int) $userId;
    }
}
