<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\BrandResource;
use App\Entity\Brand;
use App\Repository\BrandRepository;

/**
 * @implements ProviderInterface<BrandResource>
 */
readonly class BrandCollectionProvider implements ProviderInterface
{
    public function __construct(
        private BrandRepository $brandRepository,
        private CollectionPaginator $collectionPaginator,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PaginatorInterface
    {
        return $this->collectionPaginator->paginate(
            $this->brandRepository->createOrderedQueryBuilder(),
            $operation,
            $context,
            static function (Brand $entity): BrandResource {
                $resource = new BrandResource();
                $resource->id = $entity->getId();
                $resource->name = $entity->getName();

                return $resource;
            },
        );
    }
}
