<?php

// Run only against an isolated database: this check creates users and weight records.
$baseUrl = rtrim($argv[1] ?? 'http://localhost', '/');

function request(string $method, string $path, int $expectedStatus, ?array $body = null, ?string $token = null): array
{
    global $baseUrl;

    $headers = ['Accept: application/ld+json', 'Content-Type: application/ld+json'];
    if (null !== $token) {
        $headers[] = 'Authorization: Bearer '.$token;
    }

    $handle = curl_init($baseUrl.$path);
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    if (null !== $body) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }

    $response = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if (false === $response || $status !== $expectedStatus) {
        throw new RuntimeException(sprintf('%s %s: expected %d, got %d: %s %s', $method, $path, $expectedStatus, $status, curl_error($handle), $response));
    }

    return '' === $response ? [] : json_decode($response, true, flags: JSON_THROW_ON_ERROR);
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$health = request('GET', '/api/health', 200);
expect('ok' === $health['status'], 'Health check must pass through Symfony and query the database');

$email = 'upgrade-'.bin2hex(random_bytes(8)).'@example.com';
$password = 'Runtime-smoke-123';
$profile = [
    'email' => $email,
    'password' => $password,
    'name' => 'Runtime Check',
    'height' => 180,
    'targetWeight' => 75,
    'dateOfBirth' => '1990-01-01',
];
$registration = request('POST', '/api/register', 201, $profile);
expect(!empty($registration['token']), 'Registration must return a token');

$login = request('POST', '/api/login', 201, ['email' => $email, 'password' => $password]);
$token = $login['token'];
$user = request('GET', '/api/user/current', 200, token: $token);
expect($user['email'] === $email, 'Authenticated user must match');

request('GET', '/api/user/current', 401);
request('GET', '/api/user/current', 401, token: 'invalid-token');
request('POST', '/api/login', 401, ['email' => $email, 'password' => 'incorrect']);

$weight = request('POST', '/api/weight-parameters', 201, ['weight' => 80], $token);
expect(80 === $weight['weight'], 'Weight must round-trip through Doctrine and serialization');
request('POST', '/api/weight-parameters', 422, ['weight' => -1], $token);
$weights = request('GET', '/api/weight-parameters', 200, token: $token);
expect(1 === count($weights['member']), 'Only the valid weight must be persisted');

// Repeat after unauthorized requests to detect leaked authentication in worker mode.
$user = request('GET', '/api/user/current', 200, token: $token);
expect($user['email'] === $email, 'Worker must restore authentication per request');

$secondEmail = 'upgrade-'.bin2hex(random_bytes(8)).'@example.com';
$second = request('POST', '/api/register', 201, array_replace($profile, ['email' => $secondEmail]));
for ($i = 0; $i < 8; ++$i) {
    $user = request('GET', '/api/user/current', 200, token: $second['token']);
    expect($user['email'] === $secondEmail, 'Worker must switch between users');
    $weights = request('GET', '/api/weight-parameters', 200, token: $second['token']);
    expect([] === $weights['member'], 'Weights must be isolated between users');
    $user = request('GET', '/api/user/current', 200, token: $token);
    expect($user['email'] === $email, 'Worker must restore the first user');
}

echo "Runtime smoke checks passed.\n";
