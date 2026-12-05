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
readonly class FoodIntakeTotalCaloriesProvider implements ProviderInterface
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

        $calories = 0;

        foreach ($foodIntakes as $foodIntake) {
            $calories += $foodIntake->getFood()->getCalories() * $foodIntake->getAmount() / 100;
        }

        $resource = new FoodIntakeResource();
        $resource->totalCalories = (int) $calories;

        return $resource;
    }
}
