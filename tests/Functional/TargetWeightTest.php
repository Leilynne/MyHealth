<?php

namespace App\Tests\Functional;

final class TargetWeightTest extends ApiTestCase
{
    public function testFractionalTargetWeightSurvivesRegistrationAndProfileUpdate(): void
    {
        $this->authenticateUsers();
        $payload = [
            'email' => 'fractional-'.$this->email,
            'name' => 'Fractional weight',
            'password' => 'Strong-password-123!',
            'height' => 180,
            'targetWeight' => 72.55,
            'dateOfBirth' => '2000-01-01',
        ];
        $registration = $this->request('POST', '/api/register', 201, $payload);
        $token = $registration['token'];
        $profile = $this->request('GET', '/api/user/current', 200, token: $token);
        self::assertSame(72.55, $profile['targetWeight']);
        $this->request('PATCH', '/api/user/edit', 200, ['targetWeight' => 68.25], $token);
        $profile = $this->request('GET', '/api/user/current', 200, token: $token);
        self::assertSame(68.25, $profile['targetWeight']);
        $this->request('PATCH', '/api/user/edit', 422, ['targetWeight' => 0], $token);
        $this->request('PATCH', '/api/user/edit', 422, ['targetWeight' => -0.1], $token);
        $this->request('PATCH', '/api/user/edit', 200, ['targetWeight' => 70], $token);
        $profile = $this->request('GET', '/api/user/current', 200, token: $token);
        self::assertEquals(70, $profile['targetWeight']);
    }
}
