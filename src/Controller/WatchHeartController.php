<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\WatchHeart\ImportValidator;
use App\WatchHeart\WatchHeartStorage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final readonly class WatchHeartController
{
    public function __construct(private WatchHeartStorage $storage, private ImportValidator $validator)
    {
    }

    #[Route('/api/watch-heart/import', name: 'api_watch_heart_import', methods: ['POST'])]
    public function import(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        if (\strlen($request->getContent()) > ImportValidator::MAX_BODY_BYTES) {
            throw new HttpException(413, 'Import body exceeds 2 MiB.');
        }
        $batch = $this->validator->validate($request->toArray());

        return new JsonResponse($this->storage->import($user->getId(), $batch), headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/watch-heart/summary', name: 'api_watch_heart_summary', methods: ['GET'])]
    public function summary(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $from = $this->queryInteger($request, 'fromMs', 946684800000, 253402300799999);
        $to = $this->queryInteger($request, 'toMs', $from + 1, $from + 366 * 86400000);
        $points = $this->queryInteger($request, 'maxPoints', 16, 1000, 512);
        $source = $request->query->get('sourcePackage');
        if (null !== $source && (\strlen($source) > 255 || 1 !== preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+$/D', $source))) {
            throw new BadRequestHttpException('Invalid sourcePackage.');
        }

        return new JsonResponse($this->storage->summary($user->getId(), $from, $to, $points, $source), headers: ['Cache-Control' => 'no-store']);
    }

    private function queryInteger(Request $request, string $name, int $min, int $max, ?int $default = null): int
    {
        $raw = $request->query->get($name);
        if (null === $raw && null !== $default) {
            return $default;
        }
        if (null === $raw || !ctype_digit($raw) || false === ($value = filter_var($raw, FILTER_VALIDATE_INT)) || $value < $min || $value > $max) {
            throw new BadRequestHttpException('Invalid '.$name.'.');
        }

        return $value;
    }
}
