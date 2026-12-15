<?php

declare(strict_types=1);

namespace App\State\ExerciseSession;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\ExerciseSessionResource;
use App\Mapper\ExerciseSessionMapper;
use App\Repository\ExerciseSessionRepository;
use App\Security\SecurityHelperTrait;
use App\State\CollectionPaginator;
use App\State\MeasurementDateRange;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<ExerciseSessionResource>
 */
readonly class ExerciseSessionCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private MeasurementDateRange $dates,
        private ExerciseSessionRepository $exerciseSessionRepository,
        private ExerciseSessionMapper $exerciseSessionMapper,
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
            $this->exerciseSessionRepository->createFilteredQueryBuilder($user->getId(), $since, $until),
            $operation,
            $context,
            $this->exerciseSessionMapper->mapEntityToResource(...),
        );
    }
}
