<?php

declare(strict_types=1);

namespace App\State\HeartParameters;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\HeartParametersResource;
use App\Repository\HeartParametersRepository;
use App\Security\SecurityHelperTrait;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProcessorInterface<void>
 */
readonly class HeartParametersDeleteProcessor implements ProcessorInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private HeartParametersRepository $heartParametersRepository,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    /**
     * @param HeartParametersResource $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        $user = $this->getUserStrict();

        $heartParameters = $this->heartParametersRepository->findByIdAndUserId((int) $uriVariables['id'], $user->getId());
        $this->heartParametersRepository->remove($heartParameters);
    }
}
