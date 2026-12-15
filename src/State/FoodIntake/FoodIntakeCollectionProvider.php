<?php

declare(strict_types=1);

namespace App\State\FoodIntake;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\FoodIntakeResource;
use App\Mapper\FoodIntakeMapper;
use App\Repository\FoodIntakeRepository;
use App\Security\SecurityHelperTrait;
use App\State\CollectionPaginator;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<FoodIntakeResource>
 */
readonly class FoodIntakeCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private FoodIntakeDateRange $dates,
        private FoodIntakeRepository $foodIntakeRepository,
        private FoodIntakeMapper $foodIntakeMapper,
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
        [$from, $to] = $this->dates->resolve($context['filters'] ?? []);

        return $this->collectionPaginator->paginate(
            $this->foodIntakeRepository->createFilteredQueryBuilder($user->getId(), $from, $to),
            $operation,
            $context,
            $this->foodIntakeMapper->mapEntityToResource(...),
        );
    }
}
