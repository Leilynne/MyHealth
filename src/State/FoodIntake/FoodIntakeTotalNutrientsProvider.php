<?php

declare(strict_types=1);

namespace App\State\FoodIntake;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\FoodIntakeResource;
use App\Repository\FoodIntakeRepository;
use App\Security\SecurityHelperTrait;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<FoodIntakeResource>
 */
readonly class FoodIntakeTotalNutrientsProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private FoodIntakeRepository $foodIntakeRepository,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): FoodIntakeResource
    {
        $user = $this->getUserStrict();
        [$from, $to] = FoodIntakeDateRange::resolve($context['filters'] ?? [], allowPeriod: true);
        $foodIntakes = $this->foodIntakeRepository->findByFilters($user->getId(), $from, $to);

        $calories = 0.0;
        $fats = 0.0;
        $carbohydrates = 0.0;
        $proteins = 0.0;

        foreach ($foodIntakes as $foodIntake) {
            $calories += $foodIntake->getFood()->getCalories() * $foodIntake->getAmount() / 100;
            $fats += $foodIntake->getFood()->getFats() * $foodIntake->getAmount() / 100;
            $carbohydrates += $foodIntake->getFood()->getCarbohydrates() * $foodIntake->getAmount() / 100;
            $proteins += $foodIntake->getFood()->getProteins() * $foodIntake->getAmount() / 100;
        }

        $resource = new FoodIntakeResource();
        $resource->totalCalories = (int) $calories;
        $resource->totalFats = $fats;
        $resource->totalCarbohydrates = $carbohydrates;
        $resource->totalProteins = $proteins;

        return $resource;
    }
}
