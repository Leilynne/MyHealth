<?php

namespace App\Tests\Functional;

final class RateLimitTest extends ApiTestCase
{
    public function testLoginIpLimit(): void
    {
        for ($i = 0; $i < 50; ++$i) {
            $this->request('POST', '/api/login', 401, ['email' => 'missing-'.$i.'@example.com', 'password' => 'incorrect']);
        }
        $this->request('POST', '/api/login', 429, ['email' => 'another@example.com', 'password' => 'incorrect']);
        self::assertTrue((int) ($this->responseHeaders['retry-after'] ?? 0) > 0, 'IP throttling must return Retry-After');
    }

    public function testRegistrationLimit(): void
    {
        $this->authenticateUsers();
        // Two registrations above; rejected duplicate attempts also count toward the IP limit.
        for ($i = 0; $i < 3; ++$i) {
            $this->request('POST', '/api/register', 422, $this->profile);
        }
        $this->request('POST', '/api/register', 429, array_replace($this->profile, ['email' => 'rate-limited@example.com']));
        self::assertTrue((int) ($this->responseHeaders['retry-after'] ?? 0) > 0, 'Registration throttling must return Retry-After');
        self::assertSame(false, $this->connection->fetchOne('SELECT id FROM "user" WHERE email = ?', ['rate-limited@example.com']), 'Throttled registration must not create a user');
    }

    public function testRefreshLimit(): void
    {
        $this->authenticateUsers();
        // Refresh has an independent IP limit; rejected renewals count too.
        while ($this->refreshAttempts < 60) {
            $this->refresh(str_repeat('0', 64), 401);
        }
        $this->refresh($this->second['refreshToken'], 429);
        self::assertTrue((int) ($this->responseHeaders['retry-after'] ?? 0) > 0, 'Refresh throttling must return Retry-After');
        $this->request('GET', '/api/user/current', 200, token: $this->second['token']);
    }
}
