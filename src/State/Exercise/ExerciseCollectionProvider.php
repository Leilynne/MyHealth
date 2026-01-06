<?php

declare(strict_types=1);

namespace App\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\ExerciseResource;
use App\ApiResource\Filter\NameFilter;
use App\Mapper\ExerciseMapper;
use App\Repository\ExerciseRepository;
use App\Security\SecurityHelperTrait;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<ExerciseResource[]>
 */
readonly class ExerciseCollectionProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private ExerciseRepository $exerciseRepository,
        private ExerciseMapper $exerciseMapper,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    /**'
     * @return ExerciseResource[]
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $user = $this->getUserStrict();

        $nameFilter = $context['filters'][NameFilter::NAME] ?? null;

        $exercises = $this->exerciseRepository->findByFilters($user->getId(), $nameFilter);

        $output = [];

        foreach ($exercises as $exercise) {
            $output[] = $this->exerciseMapper->mapEntityToResource($exercise);
        }

        return $output;
    }
}
