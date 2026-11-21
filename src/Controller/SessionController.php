<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\AccessTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final readonly class SessionController
{
    public function __construct(private AccessTokenRepository $tokens, private EntityManagerInterface $entityManager)
    {
    }

    #[Route('/api/sessions', name: 'api_sessions', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $sessions = [];
        foreach ($this->tokens->findBy(['user' => $user], ['createdAt' => 'DESC']) as $token) {
            if (!$token->isActive(new \DateTimeImmutable())) {
                continue;
            }
            $sessions[] = [
                'id' => $token->getId(),
                'createdAt' => $token->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'expiresAt' => $token->getExpiresAt()->format(\DateTimeInterface::ATOM),
                'refreshExpiresAt' => $token->getRefreshExpiresAt()?->format(\DateTimeInterface::ATOM),
            ];
        }

        return new JsonResponse($sessions, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/sessions/{id}', name: 'api_session_revoke', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function revoke(int $id, #[CurrentUser] User $user): Response
    {
        $token = $this->tokens->findOneBy(['id' => $id, 'user' => $user]);
        if (null === $token) {
            throw new NotFoundHttpException('Session not found.');
        }
        $token->revoke();
        $this->entityManager->flush();

        return new Response(status: 204);
    }

    #[Route('/api/sessions', name: 'api_sessions_revoke_all', methods: ['DELETE'])]
    public function revokeAll(#[CurrentUser] User $user): Response
    {
        $this->tokens->revokeAll($user);

        return new Response(status: 204);
    }
}
