<?php

declare(strict_types=1);

namespace App\State\Medicine;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Filter\NameFilter;
use App\ApiResource\MedicineResource;
use App\Mapper\MedicineMapper;
use App\Repository\MedicineRepository;
use App\State\CollectionPaginator;

/**
 * @implements ProviderInterface<MedicineResource>
 */
readonly class MedicineCollectionProvider implements ProviderInterface
{
    public function __construct(
        private MedicineRepository $medicineRepository,
        private MedicineMapper $medicineMapper,
        private CollectionPaginator $collectionPaginator,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): PaginatorInterface
    {
        $nameFilter = $context['filters'][NameFilter::NAME] ?? null;

        return $this->collectionPaginator->paginate(
            $this->medicineRepository->createFilteredQueryBuilder($nameFilter),
            $operation,
            $context,
            $this->medicineMapper->mapEntityToResource(...),
        );
    }
}
