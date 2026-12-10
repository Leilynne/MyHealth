<?php

declare(strict_types=1);

namespace App\State\WeightParameters;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\WeightParametersResource;
use App\Repository\WeightParametersRepository;
use App\Security\SecurityHelperTrait;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProcessorInterface<void>
 */
readonly class WeightParametersDeleteProcessor implements ProcessorInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private WeightParametersRepository $weightParametersRepository,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    /**
     * @param WeightParametersResource $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        $user = $this->getUserStrict();

        $weightParameters = $this->weightParametersRepository->findByIdAndUserId((int) $uriVariables['id'], $user->getId());
        $this->weightParametersRepository->remove($weightParameters);
    }
}
