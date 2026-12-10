<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\CategoryResource;
use App\Entity\Category;
use App\Repository\CategoryRepository;

/**
 * @implements ProviderInterface<CategoryResource>
 */
readonly class CategoryCollectionProvider implements ProviderInterface
{
    public function __construct(
        private CategoryRepository $categoryRepository,
        private CollectionPaginator $collectionPaginator,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PaginatorInterface
    {
        return $this->collectionPaginator->paginate(
            $this->categoryRepository->createOrderedQueryBuilder(),
            $operation,
            $context,
            static function (Category $entity): CategoryResource {
                $resource = new CategoryResource();
                $resource->id = $entity->getId();
                $resource->name = $entity->getName();

                return $resource;
            },
        );
    }
}
