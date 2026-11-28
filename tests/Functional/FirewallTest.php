<?php

namespace App\Tests\Functional;

use Symfony;

final class FirewallTest extends ApiTestCase
{
    public function testMissingAndInvalidBearerTokensReturnJsonProblem(): void
    {
        foreach ([null, 'invalid-token'] as $token) {
            $problem = $this->request('GET', '/api/user/current', 401, token: $token);
            self::assertSame('application/problem+json', $this->responseHeaders['content-type']);
            self::assertSame('Bearer', $this->responseHeaders['www-authenticate']);
            self::assertStringContainsString('no-store', $this->responseHeaders['cache-control']);
            self::assertSame(401, $problem['status']);
            self::assertSame('Unauthorized', $problem['title']);
            self::assertSame('Authentication is required.', $problem['detail']);
        }
    }

    public function testPublicAndProtectedRoutes(): void
    {
        // Check hypothetical new routes too: they must be protected without a provider guard.
        $accessMap = $this->kernel->getContainer()->get('test.service_container')->get('security.access_map');
        foreach (['/api/future-endpoint', '/api/login/extra', '/api/register-extra', '/api/token/refresh/extra', '/api/health-extra'] as $path) {
            foreach (['GET', 'POST', 'PATCH', 'DELETE'] as $method) {
                [$attributes] = $accessMap->getPatterns(Symfony\Component\HttpFoundation\Request::create($path, $method));
                self::assertSame(['IS_AUTHENTICATED_FULLY'], $attributes, $method.' '.$path.' must require authentication by default');
            }
        }
        foreach ([['GET', '/api/login'], ['GET', '/api/register'], ['GET', '/api/token/refresh'], ['POST', '/api/health']] as [$method, $path]) {
            [$attributes] = $accessMap->getPatterns(Symfony\Component\HttpFoundation\Request::create($path, $method));
            self::assertSame(['IS_AUTHENTICATED_FULLY'], $attributes, 'Public exceptions must be restricted to their HTTP methods');
        }

        $health = $this->request('GET', '/api/health', 200);
        self::assertSame('ok', $health['status'], 'Health check must pass through Symfony and query the database');

        // API entrypoint/docs have no manual provider guard: the firewall must protect them.
        foreach (['/api', '/api/index.jsonld', '/api/docs', '/api/docs.jsonopenapi', '/api/brand', '/api/category', '/api/weight-parameters'] as $path) {
            $this->request('GET', $path, 401);
        }
        $this->request('POST', '/api/weight-parameters', 401, ['weight' => 80]);
        $this->request('PATCH', '/api/user/edit', 401, ['name' => 'Unauthorized']);
        $this->request('DELETE', '/api/sessions', 401);
    }
}
