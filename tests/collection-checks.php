<?php

// Included by runtime-smoke.php against its disposable database and authenticated users.
$userId = $connection->fetchOne('SELECT id FROM "user" WHERE email = ?', [$email]);
$brandId = $connection->fetchOne('INSERT INTO brand (name) VALUES (?) RETURNING id', ['Smoke brand']);
$categoryId = $connection->fetchOne('INSERT INTO category (name) VALUES (?) RETURNING id', ['Smoke category']);
$foodInput = [
    'name' => 'Fractional food', 'description' => 'Smoke test',
    'proteins' => 0.5, 'fats' => 0, 'carbohydrates' => 0,
    'calories' => 2, 'brandId' => (int) $brandId, 'categoryId' => (int) $categoryId,
];
$food = request('POST', '/api/food', 201, $foodInput, $token);
expect(0.5 === $food['proteins'] && 0.0 === (float) $food['fats'] && 0.0 === (float) $food['carbohydrates'], 'Fractional and zero nutrients must round-trip');
$storedFood = request('GET', '/api/food/'.$food['id'], 200, token: $token);
expect(0.5 === $storedFood['proteins'], 'Fractional nutrients must survive database hydration');
foreach (['proteins', 'fats', 'carbohydrates'] as $nutrient) {
    request('POST', '/api/food', 201, array_replace($foodInput, [$nutrient => 0]), $token);
    request('POST', '/api/food', 422, array_replace($foodInput, [$nutrient => -0.5]), $token);
    $missing = $foodInput;
    unset($missing[$nutrient]);
    request('POST', '/api/food', 422, $missing, $token);
}
request('POST', '/api/weight-parameters', 422, ['weight' => 0], $token);
request('POST', '/api/food-intake', 201, ['foodId' => $food['id'], 'amount' => 100, 'type' => 'breakfast'], $token);
$nutrients = request('GET', '/api/food-intake/nutrients?period=day', 200, token: $token);
expect(0.5 === $nutrients['totalProteins'], 'Nutrient totals must preserve fractions');
expect(0.0 === (float) $nutrients['totalFats'], 'Zero nutrients must remain zero in totals');

// Identical dates/names exercise the ID tie-breaker in each collection's ordering.
$exerciseId = $connection->fetchOne('INSERT INTO exercise (name, description, kcal_per_hour, system, user_id) VALUES (?, ?, ?, ?, ?) RETURNING id', ['Smoke exercise', 'Smoke', 120, 'false', $userId]);
$medicineId = $connection->fetchOne('INSERT INTO medicine (name, dose, description) VALUES (?, ?, ?) RETURNING id', ['Smoke medicine', 1, 'Smoke']);
for ($i = 0; $i < 105; ++$i) {
    $connection->insert('weight_parameters', ['real_weight' => 70 + $i / 10, 'date' => '2020-01-01 00:00:00', 'user_id' => $userId]);
    $connection->insert('heart_parameters', ['arm' => 'left', 'heart_beat' => 60 + $i, 'systola' => 120, 'diastola' => 80, 'date' => '2020-01-01 00:00:00', 'user_id' => $userId]);
    $connection->insert('food', ['name' => 'Paged food', 'description' => 'Smoke', 'proteins' => 0.5, 'fats' => 0, 'carbohydrates' => 0, 'calories' => 2, 'system' => 'false', 'brand_id' => $brandId, 'category_id' => $categoryId, 'user_id' => $userId]);
    $connection->insert('exercise', ['name' => 'Paged exercise', 'description' => 'Smoke', 'kcal_per_hour' => 120, 'system' => 'false', 'user_id' => $userId]);
    $connection->insert('exercise_session', ['duration' => $i + 1, 'performed_at' => '2020-01-01 00:00:00', 'exercise_id' => $exerciseId, 'user_id' => $userId]);
    $connection->insert('medicine', ['name' => 'Paged medicine', 'dose' => $i + 1, 'description' => 'Smoke']);
    $connection->insert('medication_schedule', ['time_of_day' => 'morning', 'medicine_id' => $medicineId, 'user_id' => $userId]);
}

foreach (['weight-parameters', 'heart-parameters', 'food', 'exercise', 'exercise-session', 'medicine', 'medication-schedule'] as $path) {
    $first = request('GET', '/api/'.$path, 200, token: $token);
    expect(30 === count($first['member']), $path.': default page must contain 30 items');
    expect($first['totalItems'] >= 105 && isset($first['view']['next']), $path.': pagination must expose total and next page');
    $next = request('GET', $first['view']['next'], 200, token: $token);
    expect(30 === count($next['member']), $path.': next page must contain 30 items');
    expect([] === array_intersect(array_map('serialize', $first['member']), array_map('serialize', $next['member'])), $path.': pages must not overlap');
    $small = request('GET', '/api/'.$path.'?itemsPerPage=7', 200, token: $token);
    expect(7 === count($small['member']), $path.': client may request a smaller page');
    $large = request('GET', '/api/'.$path.'?itemsPerPage=1000', 200, token: $token);
    expect(100 === count($large['member']), $path.': page size must be capped at 100');
    $disabled = request('GET', '/api/'.$path.'?pagination=false', 200, token: $token);
    expect(30 === count($disabled['member']), $path.': client cannot disable pagination');
    $empty = request('GET', '/api/'.$path.'?page=999', 200, token: $token);
    expect([] === $empty['member'], $path.': a page beyond the end must be empty');
    request('GET', '/api/'.$path.'?page=0', 400, token: $token);
}

$recentWeights = request('GET', '/api/weight-parameters?period=day', 200, token: $token);
expect(1 === $recentWeights['totalItems'] && 72.5 === $recentWeights['member'][0]['weight'], 'Period filters must apply before pagination');
$storedWeights = request('GET', '/api/weight-parameters?page=2', 200, token: $token);
expect(0.0 !== fmod((float) $storedWeights['member'][0]['weight'], 1), 'Fractional weights must survive database hydration');
$filteredFoods = request('GET', '/api/food?name=Fractional', 200, token: $token);
expect(4 === $filteredFoods['totalItems'], 'Name filters must apply before pagination');
foreach (['weight-parameters', 'heart-parameters', 'food', 'exercise', 'exercise-session', 'medication-schedule'] as $path) {
    $isolated = request('GET', '/api/'.$path, 200, token: $second['token']);
    expect(0 === $isolated['totalItems'] && [] === $isolated['member'], $path.': counts and pages must be isolated between users');
}

// Daily totals must include all sessions, even when there are more than one page.
$connection->executeStatement('UPDATE exercise_session SET performed_at = CURRENT_TIMESTAMP WHERE user_id = ?', [$userId]);
$exerciseTotals = request('GET', '/api/exercise-session/today-total', 200, token: $token);
expect((int) (array_sum(range(1, 105)) * 2) === $exerciseTotals['totalTodayKcal'], 'Daily totals must not be limited to one page');
