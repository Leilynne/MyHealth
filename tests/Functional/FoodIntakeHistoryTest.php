<?php

namespace App\Tests\Functional;

final class FoodIntakeHistoryTest extends ApiTestCase
{
    private array $foodInput;

    public function testHistoricalEntriesRoundTripAndDeleteByIdWithoutAffectingOtherEntries(): void
    {
        $foodId = $this->prepareFood();
        $today = $this->createIntake($foodId);
        self::assertSame(date('Y-m-d'), $today['date']);
        $first = $this->createIntake($foodId, '2024-02-28');
        $leap = $this->createIntake($foodId, '2024-02-29');
        $sameDay = $this->createIntake($foodId, '2024-02-29', 'lunch');
        $last = $this->createIntake($foodId, '2024-03-01');
        $this->createIntake($foodId, '9999-12-31');

        $current = $this->request('GET', '/api/food-intake', 200, token: $this->token);
        self::assertSame([$today['id']], array_column($current['member'], 'id'), 'Default listing must contain today only, not future entries.');
        $day = $this->request('GET', '/api/food-intake?date=2024-02-29', 200, token: $this->token);
        self::assertEqualsCanonicalizing([$leap['id'], $sameDay['id']], array_column($day['member'], 'id'));
        $range = $this->request('GET', '/api/food-intake?dateFrom=2024-02-28&dateTo=2024-03-01', 200, token: $this->token);
        self::assertEqualsCanonicalizing([$first['id'], $leap['id'], $sameDay['id'], $last['id']], array_column($range['member'], 'id'));
        self::assertSame(['2024-02-28', '2024-02-29', '2024-02-29', '2024-03-01'], array_column($range['member'], 'date'));
        $isolated = $this->request('GET', '/api/food-intake?date=2024-02-29', 200, token: $this->second['token']);
        self::assertSame([], $isolated['member']);
        $this->request('DELETE', '/api/food-intake/'.$leap['id'], 404, token: $this->second['token']);
        $this->request('DELETE', '/api/food-intake/'.$leap['id'], 401);
        $this->request('DELETE', '/api/food-intake/'.$leap['id'], 204, token: $this->token);
        $this->request('DELETE', '/api/food-intake/'.$leap['id'], 404, token: $this->token);
        $remaining = $this->request('GET', '/api/food-intake?date=2024-02-29', 200, token: $this->token);
        self::assertSame([$sameDay['id']], array_column($remaining['member'], 'id'));
        $this->request('POST', '/api/food-intake', 404, ['foodId' => $foodId, 'type' => 'breakfast', 'amount' => 100, 'date' => '2024-02-29'], $this->second['token']);
    }

    public function testNutrientsAndCaloriesUseTheSameInclusivePeriodAndRespectOwnership(): void
    {
        $foodId = $this->prepareFood();
        $otherFood = $this->request('POST', '/api/food', 201, array_replace($this->foodInput, [
            'name' => 'Second food', 'calories' => 120, 'proteins' => 2, 'fats' => 1, 'carbohydrates' => 20,
        ]), $this->token);
        $this->createIntake($foodId, '2024-01-10', amount: 150);
        $this->createIntake($otherFood['id'], '2024-01-12', amount: 75);
        $this->createIntake($foodId, '2024-01-09', amount: 1000);
        $this->createIntake($foodId, '2024-01-13', amount: 1000);
        $this->createIntake($foodId);
        $this->createIntake($foodId, '9999-12-31', amount: 1000);
        $privateFood = $this->request('POST', '/api/food', 201, $this->foodInput, $this->second['token']);
        $this->request('POST', '/api/food-intake', 201, ['foodId' => $privateFood['id'], 'type' => 'breakfast', 'amount' => 1000, 'date' => '2024-01-10'], $this->second['token']);

        $query = '?dateFrom=2024-01-10&dateTo=2024-01-12';
        $nutrients = $this->request('GET', '/api/food-intake/nutrients'.$query, 200, token: $this->token);
        self::assertSame(390, $nutrients['totalCalories']);
        self::assertSame(20.25, $nutrients['totalProteins']);
        self::assertEqualsWithDelta(9, $nutrients['totalFats'], 0.00001);
        self::assertSame(52.5, $nutrients['totalCarbohydrates']);
        $calories = $this->request('GET', '/api/food-intake/total-calories'.$query, 200, token: $this->token);
        self::assertSame($nutrients['totalCalories'], $calories['totalCalories']);
        $singleDay = $this->request('GET', '/api/food-intake/nutrients?date=2024-01-10', 200, token: $this->token);
        self::assertSame(300, $singleDay['totalCalories']);
        $equalBounds = $this->request('GET', '/api/food-intake/nutrients?dateFrom=2024-01-10&dateTo=2024-01-10', 200, token: $this->token);
        foreach (['totalCalories', 'totalProteins', 'totalFats', 'totalCarbohydrates'] as $field) {
            self::assertSame($singleDay[$field], $equalBounds[$field]);
        }
        $empty = $this->request('GET', '/api/food-intake/nutrients?date=2023-01-01', 200, token: $this->token);
        foreach (['totalCalories', 'totalProteins', 'totalFats', 'totalCarbohydrates'] as $field) {
            self::assertEquals(0, $empty[$field]);
        }
        foreach (['', '?period=day', '?period=week', '?period=month'] as $query) {
            $legacy = $this->request('GET', '/api/food-intake/nutrients'.$query, 200, token: $this->token);
            self::assertSame(200, $legacy['totalCalories'], 'Legacy periods must exclude future entries.');
            $calories = $this->request('GET', '/api/food-intake/total-calories'.$query, 200, token: $this->token);
            self::assertSame(200, $calories['totalCalories']);
        }
    }

    public function testMalformedOrAmbiguousDatesAreRejected(): void
    {
        $foodId = $this->prepareFood();
        foreach (['/api/food-intake', '/api/food-intake/nutrients', '/api/food-intake/total-calories'] as $path) {
            foreach ([
                'date=2024-02-30', 'date=2024-2-01', 'date=0000-01-01', 'date=', 'date%5B%5D=2024-01-01',
                'date=2024-01-01T10%3A00%3A00Z', 'dateFrom=2024-01-01', 'dateTo=2024-01-01',
                'dateFrom=2024-01-02&dateTo=2024-01-01',
                'date=2024-01-01&dateFrom=2024-01-01&dateTo=2024-01-02',
                'period=day&date=2024-01-01', 'period=day&dateFrom=2024-01-01&dateTo=2024-01-02',
            ] as $query) {
                $this->request('GET', $path.'?'.$query, 400, token: $this->token);
            }
        }
        foreach (['2024-02-30', '2024-2-01', '', '0000-01-01', '2024-01-01T10:00:00Z'] as $date) {
            $this->request('POST', '/api/food-intake', 422, ['foodId' => $foodId, 'type' => 'breakfast', 'amount' => 100, 'date' => $date], $this->token);
        }
        $this->request('GET', '/api/food-intake/nutrients?period=unknown', 422, token: $this->token);
        $this->request('GET', '/api/food-intake/total-calories?period=', 422, token: $this->token);
        $created = $this->request('POST', '/api/food-intake', 201, ['foodId' => $foodId, 'type' => 'breakfast', 'amount' => 100, 'date' => null], $this->token);
        self::assertSame(date('Y-m-d'), $created['date']);
    }

    public function testBulkDeleteIsLimitedToOneDayAndOneMeal(): void
    {
        $foodId = $this->prepareFood();
        $this->createIntake($foodId, '2024-01-01');
        $this->createIntake($foodId, '2024-01-01');
        $lunch = $this->createIntake($foodId, '2024-01-01', 'lunch');
        $today = $this->createIntake($foodId);
        $future = $this->createIntake($foodId, '9999-12-31');
        $this->request('DELETE', '/api/food-intake?type=breakfast&date=2024-01-01', 401);
        $this->request('DELETE', '/api/food-intake?type=breakfast&date=2024-01-01', 204, token: $this->second['token']);
        $untouched = $this->request('GET', '/api/food-intake?date=2024-01-01', 200, token: $this->token);
        self::assertCount(3, $untouched['member']);
        $this->request('DELETE', '/api/food-intake?type=breakfast&date=2024-01-01', 204, token: $this->token);
        $remaining = $this->request('GET', '/api/food-intake?date=2024-01-01', 200, token: $this->token);
        self::assertSame([$lunch['id']], array_column($remaining['member'], 'id'));
        $current = $this->request('GET', '/api/food-intake', 200, token: $this->token);
        self::assertSame([$today['id']], array_column($current['member'], 'id'));
        foreach (['' => 422, '?type=unknown' => 422, '?type=breakfast&date=2024-02-30' => 400, '?type=breakfast&dateFrom=2024-01-01&dateTo=2024-01-31' => 400] as $query => $status) {
            $this->request('DELETE', '/api/food-intake'.$query, $status, token: $this->token);
        }
        $this->request('DELETE', '/api/food-intake?type=breakfast', 204, token: $this->token);
        $empty = $this->request('GET', '/api/food-intake', 200, token: $this->token);
        self::assertSame([], $empty['member']);
        $stillFuture = $this->request('GET', '/api/food-intake?date=9999-12-31', 200, token: $this->token);
        self::assertSame([$future['id']], array_column($stillFuture['member'], 'id'));
    }

    private function prepareFood(): int
    {
        $this->authenticateUsers();
        $brandId = $this->connection->fetchOne('INSERT INTO brand (name) VALUES (?) RETURNING id', ['History brand']);
        $categoryId = $this->connection->fetchOne('INSERT INTO category (name) VALUES (?) RETURNING id', ['History category']);
        $this->foodInput = [
            'name' => 'History food', 'description' => 'Per 100 g', 'calories' => 200,
            'proteins' => 12.5, 'fats' => 5.5, 'carbohydrates' => 25,
            'brandId' => (int) $brandId, 'categoryId' => (int) $categoryId,
        ];
        $food = $this->request('POST', '/api/food', 201, $this->foodInput, $this->token);

        return $food['id'];
    }

    private function createIntake(int $foodId, ?string $date = null, string $type = 'breakfast', int $amount = 100): array
    {
        $input = ['foodId' => $foodId, 'type' => $type, 'amount' => $amount];
        if (null !== $date) {
            $input['date'] = $date;
        }

        return $this->request('POST', '/api/food-intake', 201, $input, $this->token);
    }
}
