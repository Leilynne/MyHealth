<?php

namespace App\Tests\Functional;

use App;
use Symfony;

final class AuthenticationTest extends ApiTestCase
{
    public function testIssuanceValidationAndWorkerIsolation(): void
    {
        $this->authenticateUsers();
        self::assertTrue(!empty($this->registration['token']), 'Registration must return a token');
        self::assertTrue(strtotime($this->registration['expiresAt']) > time(), 'Registration must return an expiration date');
        self::assertTrue(strtotime($this->registration['expiresAt']) <= time() + 900, 'Access lifetime must default to 15 minutes');
        self::assertSame(64, strlen($this->registration['refreshToken']), 'Registration must return a random refresh token');
        self::assertTrue(strtotime($this->registration['refreshExpiresAt']) >= time() + 7775900, 'Refresh lifetime must default to 90 days');
        self::assertTrue(str_contains($this->responseHeaders['cache-control'] ?? '', 'no-store'), 'Token responses must not be cached');

        $this->request('GET', '/api', 200, token: $this->token);
        self::assertNotSame($this->token, $this->registration['token'], 'Each login must create an independent session');
        $this->request('GET', '/api/user/current', 200, token: $this->registration['token']);
        self::assertSame($this->connection->fetchOne('SELECT token_hash FROM access_token WHERE token_hash = ?', [hash('sha256', $this->token)]), hash('sha256', $this->token), 'Database must store the token hash');
        self::assertSame(false, $this->connection->fetchOne('SELECT id FROM access_token WHERE token_hash = ?', [$this->token]), 'Database must not store bearer tokens');
        $user = $this->request('GET', '/api/user/current', 200, token: $this->token);
        self::assertSame($user['email'], $this->email, 'Authenticated user must match');

        $this->request('GET', '/api/user/current', 401);
        $this->request('GET', '/api/user/current', 401, token: 'invalid-token');
        $this->request('POST', '/api/login', 401, ['email' => $this->email, 'password' => 'incorrect']);

        $weight = $this->request('POST', '/api/weight-parameters', 201, ['weight' => 72.5], $this->token);
        self::assertSame(72.5, $weight['weight'], 'Fractional weight must round-trip through Doctrine and serialization');
        $this->request('POST', '/api/weight-parameters', 422, ['weight' => -1], $this->token);
        $weights = $this->request('GET', '/api/weight-parameters', 200, token: $this->token);
        self::assertCount(1, $weights['member'], 'Only the valid weight must be persisted');

        // Repeat after unauthorized requests to detect leaked authentication in worker mode.
        $user = $this->request('GET', '/api/user/current', 200, token: $this->token);
        self::assertSame($user['email'], $this->email, 'Worker must restore authentication per request');

        for ($i = 0; $i < 8; ++$i) {
            $user = $this->request('GET', '/api/user/current', 200, token: $this->second['token']);
            self::assertSame($user['email'], 'second-'.$this->email, 'Worker must switch between users');
            $weights = $this->request('GET', '/api/weight-parameters', 200, token: $this->second['token']);
            self::assertSame([], $weights['member'], 'Weights must be isolated between users');
            $user = $this->request('GET', '/api/user/current', 200, token: $this->token);
            self::assertSame($user['email'], $this->email, 'Worker must restore the first user');
        }
    }

    public function testRefreshRotationReplayAndExpiration(): void
    {
        $this->authenticateUsers();
        // Expired access tokens can be renewed without credentials, preserving the device session.
        $sessionId = $this->connection->fetchOne('SELECT id FROM access_token WHERE token_hash = ?', [hash('sha256', $this->token)]);
        $this->connection->executeStatement("UPDATE access_token SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second', refresh_expires_at = CURRENT_TIMESTAMP + INTERVAL '2 days' WHERE id = ?", [$sessionId]);
        $this->request('GET', '/api/user/current', 401, token: $this->token);
        $sessions = $this->request('GET', '/api/sessions', 200, token: $this->registration['token']);
        self::assertCount(2, $sessions, 'A refreshable session must be listed even when its access token expired');
        $oldAccess = $this->token;
        $renewed = $this->refresh($this->login['refreshToken']);
        self::assertNotSame($renewed['refreshToken'], $this->login['refreshToken'], 'Refresh tokens must rotate');
        self::assertTrue(strtotime($renewed['refreshExpiresAt']) >= time() + 7775900, 'Refresh must extend the inactivity deadline');
        self::assertSame($sessionId, $this->connection->fetchOne('SELECT id FROM access_token WHERE token_hash = ?', [hash('sha256', $renewed['token'])]), 'Refresh must preserve the device session ID');
        self::assertNotSame(false, $this->connection->fetchOne('SELECT id FROM refresh_token WHERE token_hash = ?', [hash('sha256', $renewed['refreshToken'])]), 'Only the refresh hash must be stored');
        self::assertSame(false, $this->connection->fetchOne('SELECT id FROM refresh_token WHERE token_hash = ?', [$renewed['refreshToken']]), 'Plaintext refresh tokens must not be stored');
        $this->request('GET', '/api/user/current', 401, token: $oldAccess);
        $this->login = $renewed;
        $this->token = $this->login['token'];
        $this->request('GET', '/api/user/current', 200, token: $this->token);
        $this->request('GET', '/api/user/current', 401, token: $this->login['refreshToken']);
        $this->refresh($this->token, 401); // An access token cannot be used as a refresh token.
        $this->refresh(str_repeat('0', 64), 401);
        $this->request('POST', '/api/token/refresh', 422, ['refreshToken' => 'invalid']);

        // Reuse of any ancestor refresh token revokes its entire session, not other devices.
        $issuer = new App\Security\TokenIssuer($this->entityManager, 900, 7776000);
        $replay = $issuer->issue($this->staleUser, $this->staleUser->getPassword());
        $replayNext = $this->refresh($replay['refreshToken']);
        $replayLatest = $this->refresh($replayNext['refreshToken']);
        $this->refresh($replay['refreshToken'], 401);
        $this->request('GET', '/api/user/current', 401, token: $replayLatest['token']);
        $this->refresh($replayLatest['refreshToken'], 401);
        $this->request('GET', '/api/user/current', 200, token: $this->token);
        $this->request('GET', '/api/user/current', 200, token: $this->second['token']);

        // Expiration of the inactivity window rejects renewal and access.
        $idle = $issuer->issue($this->staleUser, $this->staleUser->getPassword());
        $this->connection->executeStatement("UPDATE access_token SET refresh_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE token_hash = ?", [hash('sha256', $idle['token'])]);
        $this->refresh($idle['refreshToken'], 401);
        $this->request('GET', '/api/user/current', 401, token: $idle['token']);
    }

    public function testConcurrentRefreshConsumesTokenOnce(): void
    {
        $this->authenticateUsers();
        $issuer = new App\Security\TokenIssuer($this->entityManager, 900, 7776000);
        // Two simultaneous refreshes may consume a token only once. The loser detects replay.
        $concurrent = $issuer->issue($this->staleUser, $this->staleUser->getPassword());
        $multi = curl_multi_init();
        $handles = [];
        for ($i = 0; $i < 2; ++$i) {
            $handle = curl_init($this->baseUrl.'/api/token/refresh');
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
            self::assertSame(CURLM_OK, $result, 'Parallel refresh requests must execute');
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
        $this->refreshAttempts += 2;
        sort($statuses);
        self::assertSame([200, 401], $statuses, 'Only one concurrent refresh may succeed');
        $this->request('GET', '/api/user/current', 401, token: $winner['token']);
        $this->refresh($winner['refreshToken'], 401);
    }

    public function testSessionRevocationAndPasswordChange(): void
    {
        $this->authenticateUsers();
        $this->request('POST', '/api/login', 401, ['email' => $this->email, 'password' => 'incorrect']);
        // Session ownership, selective revocation, expiry and password-change invalidation.
        $this->request('GET', '/api/sessions', 401);
        $sessions = $this->request('GET', '/api/sessions', 200, token: $this->token);
        self::assertCount(2, $sessions, 'Both device sessions must remain active');
        self::assertTrue(!isset($sessions[0]['tokenHash']) && !isset($sessions[0]['token']), 'Session listing must not expose credentials');
        $registrationId = $this->connection->fetchOne('SELECT id FROM access_token WHERE token_hash = ?', [hash('sha256', $this->registration['token'])]);
        $this->request('DELETE', '/api/sessions/'.$registrationId, 404, token: $this->second['token']);
        $this->request('DELETE', '/api/sessions/'.$registrationId, 204, token: $this->token);
        $this->request('GET', '/api/user/current', 401, token: $this->registration['token']);
        $this->refresh($this->registration['refreshToken'], 401);
        $this->request('GET', '/api/user/current', 200, token: $this->token);

        $third = $this->request('POST', '/api/login', 201, ['email' => $this->email, 'password' => $this->password]);
        $this->connection->executeStatement("UPDATE access_token SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE token_hash = ?", [hash('sha256', $third['token'])]);
        $this->request('GET', '/api/user/current', 401, token: $third['token']);
        $this->connection->executeStatement('UPDATE access_token SET expires_at = ? WHERE token_hash = ?', [new \DateTimeImmutable($third['expiresAt'])->format('Y-m-d H:i:s'), hash('sha256', $third['token'])]);
        $this->request('GET', '/api/user/current', 200, token: $third['token']);
        $now = new \DateTimeImmutable();
        $boundary = new App\Entity\AccessToken(new App\Entity\User(), 'unused', $now, $now);
        self::assertFalse($boundary->isValid($now), 'A token must be rejected exactly at expiration');

        $this->request('PATCH', '/api/user/edit', 200, ['name' => 'Updated Name'], $this->token);
        $this->request('GET', '/api/user/current', 200, token: $this->token);
        $newPassword = 'Changed-password-123';
        $this->request('PATCH', '/api/user/edit', 200, ['password' => $newPassword], $this->token);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM access_token t JOIN "user" u ON u.id = t.user_id WHERE u.email = ? AND t.revoked_at IS NULL', [$this->email]), 'Changing password must revoke every session');
        $this->request('GET', '/api/user/current', 401, token: $this->token);
        $this->request('GET', '/api/user/current', 401, token: $third['token']);
        $this->refresh($this->login['refreshToken'], 401);
        $this->refresh($third['refreshToken'], 401);
        $afterChange = $this->request('POST', '/api/login', 201, ['email' => $this->email, 'password' => $newPassword]);
        $this->request('POST', '/api/login', 401, ['email' => $this->email, 'password' => $this->password]);
        // Five attempts (including successful attempts) have been consumed for this IP/email.
        $this->request('POST', '/api/login', 429, ['email' => strtoupper($this->email), 'password' => $newPassword]);
        self::assertTrue((int) ($this->responseHeaders['retry-after'] ?? 0) > 0, 'Login throttling must return Retry-After');
        $this->request('GET', '/api/user/current', 200, token: $afterChange['token']);
        $this->request('DELETE', '/api/sessions', 204, token: $afterChange['token']);
        $this->request('GET', '/api/user/current', 401, token: $afterChange['token']);
        $this->refresh($afterChange['refreshToken'], 401);
        $this->request('GET', '/api/user/current', 200, token: $this->second['token']);

        $tokenCount = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM access_token');
        try {
            new App\Security\TokenIssuer($this->entityManager, 900, 7776000)->issue($this->staleUser, $this->staleUser->getPassword());
            throw new \RuntimeException('A login verified before a password change must not issue a session afterward');
        } catch (Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException) {
            self::assertSame($tokenCount, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM access_token'), 'Rejected stale credentials must not persist a token');
        }
    }
}
