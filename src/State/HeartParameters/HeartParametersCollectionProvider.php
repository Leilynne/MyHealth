<?php

declare(strict_types=1);

namespace App\State\HeartParameters;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\HeartParametersResource;
use App\Mapper\HeartParametersMapper;
use App\Repository\HeartParametersRepository;
use App\Security\SecurityHelperTrait;
use App\State\CollectionPaginator;
use App\State\MeasurementDateRange;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<HeartParametersResource>
 */
readonly class HeartParametersCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private MeasurementDateRange $dates,
        private HeartParametersRepository $heartParametersRepository,
        private HeartParametersMapper $heartParametersMapper,
        private CollectionPaginator $collectionPaginator,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PaginatorInterface
    {
        $user = $this->getUserStrict();

        [$since, $until] = $this->dates->resolve($context['filters'] ?? []);

        return $this->collectionPaginator->paginate(
            $this->heartParametersRepository->createFilteredQueryBuilder($user->getId(), $since, $until),
            $operation,
            $context,
            $this->heartParametersMapper->mapEntityToResource(...),
        );
    }
}
