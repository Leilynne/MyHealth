<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class HealthController
{
    #[Route('/api/health', name: 'api_health', methods: ['GET'])]
    public function __invoke(Connection $connection): JsonResponse
    {
        try {
            $connection->executeQuery('SELECT 1')->fetchOne();
        } catch (\Throwable) {
            // Drop a failed connection so a long-lived worker can recover next time.
            $connection->close();

            return new JsonResponse(['status' => 'unavailable'], 503, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['status' => 'ok'], headers: ['Cache-Control' => 'no-store']);
    }
}
