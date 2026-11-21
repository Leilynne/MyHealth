<?php

declare(strict_types=1);

namespace App\State\Auth;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\RegisterResource;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AuthRateLimiter;
use App\Security\TokenIssuer;
use Random\RandomException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @implements ProcessorInterface<RegisterResource>
 */
readonly class RegisterProcessor implements ProcessorInterface
{
    public function __construct(
        private UserRepository $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private TokenIssuer $tokenIssuer,
        private AuthRateLimiter $rateLimiter,
    ) {
    }

    /**
     * @param RegisterResource $data
     *
     * @throws RandomException
     * @throws \DateMalformedStringException
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): RegisterResource
    {
        $this->rateLimiter->register();

        $existingUser = $this->userRepository->findOneBy(['email' => $data->email]);
        if ($existingUser) {
            throw new UnprocessableEntityHttpException('User with this email already exists');
        }

        $user = new User();
        $user->setEmail($data->email);
        $user->setName($data->name);
        $user->setHeight($data->height);
        $user->setTargetWeight($data->targetWeight);
        $user->setDateOfBirth(new \DateTimeImmutable($data->dateOfBirth));

        $user->setPassword($this->passwordHasher->hashPassword($user, $data->password));

        $issued = $this->tokenIssuer->issue($user);

        $output = new RegisterResource();
        $output->token = $issued['token'];
        $output->expiresAt = $issued['expiresAt'];
        $output->refreshToken = $issued['refreshToken'];
        $output->refreshExpiresAt = $issued['refreshExpiresAt'];

        return $output;
    }
}
