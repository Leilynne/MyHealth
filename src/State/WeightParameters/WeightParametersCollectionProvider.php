<?php

declare(strict_types=1);

namespace App\State\WeightParameters;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Filter\PeriodFilter;
use App\ApiResource\WeightParametersResource;
use App\Enum\PeriodEnum;
use App\Mapper\WeightParametersMapper;
use App\Repository\WeightParametersRepository;
use App\Security\SecurityHelperTrait;
use App\State\CollectionPaginator;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<WeightParametersResource>
 */
readonly class WeightParametersCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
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

        $periodValue = $context['filters'][PeriodFilter::NAME] ?? '';
        $since = match (PeriodEnum::tryFrom($periodValue)) {
            null => null,
            PeriodEnum::Day => new \DateTimeImmutable('-1 day'),
            PeriodEnum::Week => new \DateTimeImmutable('-1 week'),
            PeriodEnum::Month => new \DateTimeImmutable('-1 month'),
        };

        return $this->collectionPaginator->paginate(
            $this->weightParametersRepository->createFilteredQueryBuilder($user->getId(), $since),
            $operation,
            $context,
            $this->weightParametersMapper->mapEntityToResource(...),
        );
    }
}
