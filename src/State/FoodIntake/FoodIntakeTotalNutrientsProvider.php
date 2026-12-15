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
        private FoodIntakeDateRange $dates,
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
        [$from, $to] = $this->dates->resolve($context['filters'] ?? []);
        $totals = $this->foodIntakeRepository->totals($user->getId(), $from, $to);

        $resource = new FoodIntakeResource();
        $resource->totalCalories = (int) $totals['calories'];
        $resource->totalFats = $totals['fats'];
        $resource->totalCarbohydrates = $totals['carbohydrates'];
        $resource->totalProteins = $totals['proteins'];

        return $resource;
    }
}
