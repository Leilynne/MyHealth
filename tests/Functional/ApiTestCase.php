<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

abstract class ApiTestCase extends TestCase
{
    protected Kernel $kernel;
    protected Connection $connection;
    protected EntityManagerInterface $entityManager;
    protected string $baseUrl;
    protected array $responseHeaders = [];
    protected int $refreshAttempts = 0;
    protected string $email;
    protected string $password = 'Runtime-smoke-123';
    protected array $profile;
    protected array $registration;
    protected array $login;
    protected string $token;
    protected array $second;
    protected User $staleUser;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('test', getenv('APP_ENV'), 'Run against compose.test.yaml only.');
        self::assertSame('1', getenv('TEST_DATABASE_RESET'), 'Explicit permission to reset the disposable database is required.');
        $this->baseUrl = rtrim(getenv('TEST_BASE_URL') ?: 'http://localhost', '/');
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        $this->connection = $container->get('doctrine')->getConnection();
        $this->entityManager = $container->get('doctrine')->getManager();
        $container->get('cache.rate_limiter')->clear();
        $tables = $this->connection->fetchFirstColumn("SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename <> 'doctrine_migration_versions'");
        if ([] !== $tables) {
            $this->connection->executeStatement('TRUNCATE TABLE '.implode(', ', array_map($this->connection->quoteIdentifier(...), $tables)).' RESTART IDENTITY CASCADE');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        parent::tearDown();
    }

    protected function authenticateUsers(): void
    {
        $this->email = 'phpunit-'.bin2hex(random_bytes(8)).'@example.com';
        $this->profile = [
            'email' => $this->email, 'password' => $this->password,
            'name' => 'PHPUnit User', 'height' => 180,
            'targetWeight' => 75, 'dateOfBirth' => '1990-01-01',
        ];
        $this->registration = $this->request('POST', '/api/register', 201, $this->profile);
        $this->login = $this->request('POST', '/api/login', 201, ['email' => $this->email, 'password' => $this->password]);
        $this->token = $this->login['token'];
        $this->staleUser = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $this->email]);
        $this->second = $this->request('POST', '/api/register', 201, array_replace($this->profile, ['email' => 'second-'.$this->email]));
    }

    protected function request(string $method, string $path, int $expectedStatus, ?array $body = null, ?string $token = null, string $format = 'application/ld+json'): array
    {
        $this->responseHeaders = [];

        $headers = ['Accept: '.$format, 'Content-Type: '.('PATCH' === $method ? 'application/merge-patch+json' : $format)];
        if (null !== $token) {
            $headers[] = 'Authorization: Bearer '.$token;
        }

        $handle = curl_init($this->baseUrl.$path);
        curl_setopt_array($handle, [
            CURLOPT_HEADERFUNCTION => function ($handle, string $header): int {
                $parts = explode(':', $header, 2);
                if (2 === count($parts)) {
                    $this->responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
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
        self::assertNotFalse($response, $method.' '.$path.': '.curl_error($handle));
        self::assertSame($expectedStatus, $status, $method.' '.$path.': '.$response);

        return '' === $response ? [] : json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    }

    protected function refresh(string $token, int $expectedStatus = 200): array
    {
        ++$this->refreshAttempts;
        $response = $this->request('POST', '/api/token/refresh', $expectedStatus, ['refreshToken' => $token]);
        self::assertTrue(str_contains($this->responseHeaders['cache-control'] ?? '', 'no-store'), 'Refresh responses must not be cached');

        return $response;
    }
}
