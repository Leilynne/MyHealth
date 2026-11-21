<?php

declare(strict_types=1);

namespace App\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\PaginatorInterface;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\ExerciseResource;
use App\ApiResource\Filter\NameFilter;
use App\Mapper\ExerciseMapper;
use App\Repository\ExerciseRepository;
use App\Security\SecurityHelperTrait;
use App\State\CollectionPaginator;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<ExerciseResource>
 */
readonly class ExerciseCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private ExerciseRepository $exerciseRepository,
        private ExerciseMapper $exerciseMapper,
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
            $this->exerciseRepository->createFilteredQueryBuilder($user->getId(), $nameFilter),
            $operation,
            $context,
            $this->exerciseMapper->mapEntityToResource(...),
        );
    }
}
