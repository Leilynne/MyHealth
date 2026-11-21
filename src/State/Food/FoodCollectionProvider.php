<?php

declare(strict_types=1);

namespace App\State\Food;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Filter\NameFilter;
use App\ApiResource\FoodResource;
use App\Mapper\FoodMapper;
use App\Repository\FoodRepository;
use App\Security\SecurityHelperTrait;
use App\State\CollectionPaginator;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<FoodResource>
 */
readonly class FoodCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private FoodRepository $foodRepository,
        private FoodMapper $foodMapper,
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

        $nameFilter = $context['filters'][NameFilter::NAME] ?? null;

        return $this->collectionPaginator->paginate(
            $this->foodRepository->createFilteredQueryBuilder($user->getId(), $nameFilter),
            $operation,
            $context,
            $this->foodMapper->mapEntityToResource(...),
        );
    }
}
