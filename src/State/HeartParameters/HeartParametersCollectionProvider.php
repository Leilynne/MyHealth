<?php

declare(strict_types=1);

namespace App\State\HeartParameters;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use ApiPlatform\State\Pagination\PaginatorInterface;
use App\State\CollectionPaginator;
use App\ApiResource\Filter\PeriodFilter;
use App\ApiResource\HeartParametersResource;
use App\Enum\PeriodEnum;
use App\Mapper\HeartParametersMapper;
use App\Repository\HeartParametersRepository;
use App\Security\SecurityHelperTrait;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<HeartParametersResource>
 */
readonly class HeartParametersCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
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

        $periodValue = $context['filters'][PeriodFilter::NAME] ?? '';
        $since = match (PeriodEnum::tryFrom($periodValue)) {
            null => null,
            PeriodEnum::Day => new \DateTimeImmutable('-1 day'),
            PeriodEnum::Week => new \DateTimeImmutable('-1 week'),
            PeriodEnum::Month => new \DateTimeImmutable('-1 month'),
        };

        return $this->collectionPaginator->paginate(
            $this->heartParametersRepository->createFilteredQueryBuilder($user->getId(), $since),
            $operation,
            $context,
            $this->heartParametersMapper->mapEntityToResource(...),
        );
    }
}
