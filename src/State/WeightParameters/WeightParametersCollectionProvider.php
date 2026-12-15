<?php

declare(strict_types=1);

namespace App\State\WeightParameters;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\WeightParametersResource;
use App\Mapper\WeightParametersMapper;
use App\Repository\WeightParametersRepository;
use App\Security\SecurityHelperTrait;
use App\State\CollectionPaginator;
use App\State\MeasurementDateRange;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<WeightParametersResource>
 */
readonly class WeightParametersCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private MeasurementDateRange $dates,
        private WeightParametersRepository $weightParametersRepository,
        private WeightParametersMapper $weightParametersMapper,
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
            $this->weightParametersRepository->createFilteredQueryBuilder($user->getId(), $since, $until),
            $operation,
            $context,
            $this->weightParametersMapper->mapEntityToResource(...),
        );
    }
}
