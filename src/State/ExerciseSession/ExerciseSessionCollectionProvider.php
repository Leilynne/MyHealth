<?php

declare(strict_types=1);

namespace App\State\ExerciseSession;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use ApiPlatform\State\Pagination\PaginatorInterface;
use App\State\CollectionPaginator;
use App\ApiResource\ExerciseSessionResource;
use App\ApiResource\Filter\PeriodFilter;
use App\Enum\PeriodEnum;
use App\Mapper\ExerciseSessionMapper;
use App\Repository\ExerciseSessionRepository;
use App\Security\SecurityHelperTrait;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<ExerciseSessionResource>
 */
readonly class ExerciseSessionCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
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

        $periodFilter = $context['filters'][PeriodFilter::NAME] ?? '';

        $since = match (PeriodEnum::tryFrom($periodFilter)) {
            null => null,
            PeriodEnum::Day => new \DateTimeImmutable('today'),
            PeriodEnum::Week => new \DateTimeImmutable('-1 week'),
            PeriodEnum::Month => new \DateTimeImmutable('-1 month'),
        };

        return $this->collectionPaginator->paginate(
            $this->exerciseSessionRepository->createFilteredQueryBuilder($user->getId(), $since),
            $operation,
            $context,
            $this->exerciseSessionMapper->mapEntityToResource(...),
        );
    }
}
