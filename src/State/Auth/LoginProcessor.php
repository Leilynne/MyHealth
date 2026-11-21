<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\LoginResource;
use App\Repository\UserRepository;
use App\Security\AuthRateLimiter;
use App\Security\TokenIssuer;
use Random\RandomException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @implements ProcessorInterface<LoginResource>
 */
readonly class LoginProcessor implements ProcessorInterface
{
    public function __construct(
        private UserRepository $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private TokenIssuer $tokenIssuer,
        private AuthRateLimiter $rateLimiter,
    ) {
    }

    /**
     * @param LoginResource $data
     *
     * @throws RandomException
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): LoginResource
    {
        $this->rateLimiter->login($data->email);

        $user = $this->userRepository->findOneBy(['email' => $data->email]);

        if (null === $user || false === $this->passwordHasher->isPasswordValid($user, $data->password)) {
            throw new UnauthorizedHttpException('Bearer', 'Invalid credentials');
        }

        $issued = $this->tokenIssuer->issue($user, $user->getPassword());

        $output = new LoginResource();
        $output->token = $issued['token'];
        $output->expiresAt = $issued['expiresAt'];
        $output->refreshToken = $issued['refreshToken'];
        $output->refreshExpiresAt = $issued['refreshExpiresAt'];

        return $output;
    }
}
