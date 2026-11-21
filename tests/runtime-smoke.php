<?php

// Run only against an isolated database: this check creates users and weight records.
require dirname(__DIR__).'/vendor/autoload.php';

$kernel = new App\Kernel('test', false);
$kernel->boot();
$connection = $kernel->getContainer()->get('doctrine')->getConnection();

$refreshAttempts = 0;
$baseUrl = rtrim($argv[1] ?? 'http://localhost', '/');

function request(string $method, string $path, int $expectedStatus, ?array $body = null, ?string $token = null): array
{
    global $baseUrl, $responseHeaders;
    $responseHeaders = [];

    $headers = ['Accept: application/ld+json', 'Content-Type: '.('PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json')];
    if (null !== $token) {
        $headers[] = 'Authorization: Bearer '.$token;
    }

    $handle = curl_init($baseUrl.$path);
    curl_setopt_array($handle, [
        CURLOPT_HEADERFUNCTION => function ($handle, string $header) use (&$responseHeaders): int {
            $parts = explode(':', $header, 2);
            if (2 === count($parts)) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return strlen($header);
        },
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

function refresh(string $token, int $expectedStatus = 200): array
{
    global $refreshAttempts, $responseHeaders;
    ++$refreshAttempts;
    $response = request('POST', '/api/token/refresh', $expectedStatus, ['refreshToken' => $token]);
    expect(str_contains($responseHeaders['cache-control'] ?? '', 'no-store'), 'Refresh responses must not be cached');

    return $response;
}

// Check hypothetical new routes too: they must be protected without a provider guard.
$accessMap = $kernel->getContainer()->get('test.service_container')->get('security.access_map');
foreach (['/api/future-endpoint', '/api/login/extra', '/api/register-extra', '/api/token/refresh/extra', '/api/health-extra'] as $path) {
    foreach (['GET', 'POST', 'PATCH', 'DELETE'] as $method) {
        [$attributes] = $accessMap->getPatterns(Symfony\Component\HttpFoundation\Request::create($path, $method));
        expect(['IS_AUTHENTICATED_FULLY'] === $attributes, $method.' '.$path.' must require authentication by default');
    }
}
foreach ([['GET', '/api/login'], ['GET', '/api/register'], ['GET', '/api/token/refresh'], ['POST', '/api/health']] as [$method, $path]) {
    [$attributes] = $accessMap->getPatterns(Symfony\Component\HttpFoundation\Request::create($path, $method));
    expect(['IS_AUTHENTICATED_FULLY'] === $attributes, 'Public exceptions must be restricted to their HTTP methods');
}

$health = request('GET', '/api/health', 200);
expect('ok' === $health['status'], 'Health check must pass through Symfony and query the database');

// API entrypoint/docs have no manual provider guard: the firewall must protect them.
foreach (['/api', '/api/index.jsonld', '/api/docs', '/api/docs.jsonopenapi', '/api/brand', '/api/category', '/api/weight-parameters'] as $path) {
    request('GET', $path, 401);
}
request('POST', '/api/weight-parameters', 401, ['weight' => 80]);
request('PATCH', '/api/user/edit', 401, ['name' => 'Unauthorized']);
request('DELETE', '/api/sessions', 401);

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
expect(strtotime($registration['expiresAt']) > time(), 'Registration must return an expiration date');
expect(strtotime($registration['expiresAt']) <= time() + 900, 'Access lifetime must default to 15 minutes');
expect(64 === strlen($registration['refreshToken']), 'Registration must return a random refresh token');
expect(strtotime($registration['refreshExpiresAt']) >= time() + 7775900, 'Refresh lifetime must default to 90 days');
expect(str_contains($responseHeaders['cache-control'] ?? '', 'no-store'), 'Token responses must not be cached');

$login = request('POST', '/api/login', 201, ['email' => $email, 'password' => $password]);
$token = $login['token'];
request('GET', '/api', 200, token: $token);
$entityManager = $kernel->getContainer()->get('doctrine')->getManager();
// Keep the user loaded before the HTTP password change to simulate an overlapping login.
$staleUser = $entityManager->getRepository(App\Entity\User::class)->findOneBy(['email' => $email]);
expect($token !== $registration['token'], 'Each login must create an independent session');
request('GET', '/api/user/current', 200, token: $registration['token']);
expect($connection->fetchOne('SELECT token_hash FROM access_token WHERE token_hash = ?', [hash('sha256', $token)]) === hash('sha256', $token), 'Database must store the token hash');
expect(false === $connection->fetchOne('SELECT id FROM access_token WHERE token_hash = ?', [$token]), 'Database must not store bearer tokens');
$user = request('GET', '/api/user/current', 200, token: $token);
expect($user['email'] === $email, 'Authenticated user must match');

request('GET', '/api/user/current', 401);
request('GET', '/api/user/current', 401, token: 'invalid-token');
request('POST', '/api/login', 401, ['email' => $email, 'password' => 'incorrect']);

$weight = request('POST', '/api/weight-parameters', 201, ['weight' => 72.5], $token);
expect(72.5 === $weight['weight'], 'Fractional weight must round-trip through Doctrine and serialization');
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

require __DIR__.'/collection-checks.php';

// Expired access tokens can be renewed without credentials, preserving the device session.
$sessionId = $connection->fetchOne('SELECT id FROM access_token WHERE token_hash = ?', [hash('sha256', $token)]);
$connection->executeStatement("UPDATE access_token SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second', refresh_expires_at = CURRENT_TIMESTAMP + INTERVAL '2 days' WHERE id = ?", [$sessionId]);
request('GET', '/api/user/current', 401, token: $token);
$sessions = request('GET', '/api/sessions', 200, token: $registration['token']);
expect(2 === count($sessions), 'A refreshable session must be listed even when its access token expired');
$oldAccess = $token;
$renewed = refresh($login['refreshToken']);
expect($renewed['refreshToken'] !== $login['refreshToken'], 'Refresh tokens must rotate');
expect(strtotime($renewed['refreshExpiresAt']) >= time() + 7775900, 'Refresh must extend the inactivity deadline');
expect($sessionId === $connection->fetchOne('SELECT id FROM access_token WHERE token_hash = ?', [hash('sha256', $renewed['token'])]), 'Refresh must preserve the device session ID');
expect(false !== $connection->fetchOne('SELECT id FROM refresh_token WHERE token_hash = ?', [hash('sha256', $renewed['refreshToken'])]), 'Only the refresh hash must be stored');
expect(false === $connection->fetchOne('SELECT id FROM refresh_token WHERE token_hash = ?', [$renewed['refreshToken']]), 'Plaintext refresh tokens must not be stored');
request('GET', '/api/user/current', 401, token: $oldAccess);
$login = $renewed;
$token = $login['token'];
request('GET', '/api/user/current', 200, token: $token);
request('GET', '/api/user/current', 401, token: $login['refreshToken']);
refresh($token, 401); // An access token cannot be used as a refresh token.
refresh(str_repeat('0', 64), 401);
request('POST', '/api/token/refresh', 422, ['refreshToken' => 'invalid']);

// Reuse of any ancestor refresh token revokes its entire session, not other devices.
$issuer = new App\Security\TokenIssuer($entityManager, 900, 7776000);
$replay = $issuer->issue($staleUser, $staleUser->getPassword());
$replayNext = refresh($replay['refreshToken']);
$replayLatest = refresh($replayNext['refreshToken']);
refresh($replay['refreshToken'], 401);
request('GET', '/api/user/current', 401, token: $replayLatest['token']);
refresh($replayLatest['refreshToken'], 401);
request('GET', '/api/user/current', 200, token: $token);
request('GET', '/api/user/current', 200, token: $second['token']);

// Expiration of the inactivity window rejects renewal and access.
$idle = $issuer->issue($staleUser, $staleUser->getPassword());
$connection->executeStatement("UPDATE access_token SET refresh_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE token_hash = ?", [hash('sha256', $idle['token'])]);
refresh($idle['refreshToken'], 401);
request('GET', '/api/user/current', 401, token: $idle['token']);

// Two simultaneous refreshes may consume a token only once. The loser detects replay.
$concurrent = $issuer->issue($staleUser, $staleUser->getPassword());
$multi = curl_multi_init();
$handles = [];
for ($i = 0; $i < 2; ++$i) {
    $handle = curl_init($baseUrl.'/api/token/refresh');
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Accept: application/ld+json', 'Content-Type: application/ld+json'],
        CURLOPT_POSTFIELDS => json_encode(['refreshToken' => $concurrent['refreshToken']], JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $handles[] = $handle;
    curl_multi_add_handle($multi, $handle);
}
do {
    $result = curl_multi_exec($multi, $running);
    expect(CURLM_OK === $result, 'Parallel refresh requests must execute');
    if ($running) {
        curl_multi_select($multi, 1.0);
    }
} while ($running);
$statuses = [];
$winner = null;
foreach ($handles as $handle) {
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $statuses[] = $status;
    if (200 === $status) {
        $winner = json_decode(curl_multi_getcontent($handle), true, flags: JSON_THROW_ON_ERROR);
    }
    curl_multi_remove_handle($multi, $handle);
}
curl_multi_close($multi);
$refreshAttempts += 2;
sort($statuses);
expect([200, 401] === $statuses, 'Only one concurrent refresh may succeed');
request('GET', '/api/user/current', 401, token: $winner['token']);
refresh($winner['refreshToken'], 401);

// Session ownership, selective revocation, expiry and password-change invalidation.
request('GET', '/api/sessions', 401);
$sessions = request('GET', '/api/sessions', 200, token: $token);
expect(2 === count($sessions), 'Both device sessions must remain active');
expect(!isset($sessions[0]['tokenHash']) && !isset($sessions[0]['token']), 'Session listing must not expose credentials');
$registrationId = $connection->fetchOne('SELECT id FROM access_token WHERE token_hash = ?', [hash('sha256', $registration['token'])]);
request('DELETE', '/api/sessions/'.$registrationId, 404, token: $second['token']);
request('DELETE', '/api/sessions/'.$registrationId, 204, token: $token);
request('GET', '/api/user/current', 401, token: $registration['token']);
refresh($registration['refreshToken'], 401);
request('GET', '/api/user/current', 200, token: $token);

$third = request('POST', '/api/login', 201, ['email' => $email, 'password' => $password]);
$connection->executeStatement("UPDATE access_token SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE token_hash = ?", [hash('sha256', $third['token'])]);
request('GET', '/api/user/current', 401, token: $third['token']);
$connection->executeStatement('UPDATE access_token SET expires_at = ? WHERE token_hash = ?', [new DateTimeImmutable($third['expiresAt'])->format('Y-m-d H:i:s'), hash('sha256', $third['token'])]);
request('GET', '/api/user/current', 200, token: $third['token']);
$now = new DateTimeImmutable();
$boundary = new App\Entity\AccessToken(new App\Entity\User(), 'unused', $now, $now);
expect(!$boundary->isValid($now), 'A token must be rejected exactly at expiration');

request('PATCH', '/api/user/edit', 200, ['name' => 'Updated Name'], $token);
request('GET', '/api/user/current', 200, token: $token);
$newPassword = 'Changed-password-123';
request('PATCH', '/api/user/edit', 200, ['password' => $newPassword], $token);
expect(0 === (int) $connection->fetchOne('SELECT COUNT(*) FROM access_token t JOIN "user" u ON u.id = t.user_id WHERE u.email = ? AND t.revoked_at IS NULL', [$email]), 'Changing password must revoke every session');
request('GET', '/api/user/current', 401, token: $token);
request('GET', '/api/user/current', 401, token: $third['token']);
refresh($login['refreshToken'], 401);
refresh($third['refreshToken'], 401);
$afterChange = request('POST', '/api/login', 201, ['email' => $email, 'password' => $newPassword]);
request('POST', '/api/login', 401, ['email' => $email, 'password' => $password]);
// Five attempts (including successful attempts) have been consumed for this IP/email.
request('POST', '/api/login', 429, ['email' => strtoupper($email), 'password' => $newPassword]);
expect((int) ($responseHeaders['retry-after'] ?? 0) > 0, 'Login throttling must return Retry-After');
request('GET', '/api/user/current', 200, token: $afterChange['token']);
request('DELETE', '/api/sessions', 204, token: $afterChange['token']);
request('GET', '/api/user/current', 401, token: $afterChange['token']);
refresh($afterChange['refreshToken'], 401);
request('GET', '/api/user/current', 200, token: $second['token']);

// Changing emails cannot bypass the aggregate IP login limit (six attempts above).
for ($i = 0; $i < 44; ++$i) {
    request('POST', '/api/login', 401, ['email' => 'missing-'.$i.'@example.com', 'password' => 'incorrect']);
}
request('POST', '/api/login', 429, ['email' => 'another@example.com', 'password' => 'incorrect']);
expect((int) ($responseHeaders['retry-after'] ?? 0) > 0, 'IP throttling must return Retry-After');

// Two registrations above; rejected duplicate attempts also count toward the IP limit.
for ($i = 0; $i < 3; ++$i) {
    request('POST', '/api/register', 422, $profile);
}
request('POST', '/api/register', 429, array_replace($profile, ['email' => 'rate-limited@example.com']));
expect((int) ($responseHeaders['retry-after'] ?? 0) > 0, 'Registration throttling must return Retry-After');
expect(false === $connection->fetchOne('SELECT id FROM "user" WHERE email = ?', ['rate-limited@example.com']), 'Throttled registration must not create a user');

// Refresh has an independent IP limit; rejected renewals count too.
while ($refreshAttempts < 60) {
    refresh(str_repeat('0', 64), 401);
}
refresh($second['refreshToken'], 429);
expect((int) ($responseHeaders['retry-after'] ?? 0) > 0, 'Refresh throttling must return Retry-After');
request('GET', '/api/user/current', 200, token: $second['token']);

$tokenCount = (int) $connection->fetchOne('SELECT COUNT(*) FROM access_token');
try {
    new App\Security\TokenIssuer($entityManager, 900, 7776000)->issue($staleUser, $staleUser->getPassword());
    throw new RuntimeException('A login verified before a password change must not issue a session afterward');
} catch (Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException) {
    expect($tokenCount === (int) $connection->fetchOne('SELECT COUNT(*) FROM access_token'), 'Rejected stale credentials must not persist a token');
}

$kernel->shutdown();
echo "Runtime and authentication smoke checks passed.\n";
