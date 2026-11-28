<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class ApiAuthenticationFailureHandler implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface
{
    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new JsonResponse([
            'type' => 'about:blank',
            'title' => 'Unauthorized',
            'status' => Response::HTTP_UNAUTHORIZED,
            'detail' => 'Authentication is required.',
        ], Response::HTTP_UNAUTHORIZED, [
            'Content-Type' => 'application/problem+json',
            'WWW-Authenticate' => 'Bearer',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->start($request, $exception);
    }
}
