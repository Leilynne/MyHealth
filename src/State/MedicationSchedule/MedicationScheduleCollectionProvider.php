<?php

declare(strict_types=1);

namespace App\State\MedicationSchedule;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\MedicationScheduleResource;
use App\Mapper\MedicationScheduleMapper;
use App\Repository\MedicationScheduleRepository;
use App\Security\SecurityHelperTrait;
use App\State\CollectionPaginator;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<MedicationScheduleResource>
 */
readonly class MedicationScheduleCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private MedicationScheduleRepository $medicationScheduleRepository,
        private MedicationScheduleMapper $medicationScheduleMapper,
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

        return $this->collectionPaginator->paginate(
            $this->medicationScheduleRepository->createUserQueryBuilder($user->getId()),
            $operation,
            $context,
            $this->medicationScheduleMapper->mapEntityToResource(...),
        );
    }
}
