<?php

declare(strict_types=1);

namespace App\State\FoodIntake;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Filter\FoodIntakeFilter;
use App\ApiResource\FoodIntakeResource;
use App\Enum\FoodIntakeTypeEnum;
use App\Repository\FoodIntakeRepository;
use App\Security\SecurityHelperTrait;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProcessorInterface<void>
 */
readonly class FoodIntakeDeleteByTypeProcessor implements ProcessorInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private FoodIntakeDateRange $dates,
        private FoodIntakeRepository $foodIntakeRepository,
        private RequestStack $requestStack,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    /**
     * @param FoodIntakeResource $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        $user = $this->getUserStrict();
        $filters = $this->requestStack->getCurrentRequest()?->query->all() ?? [];
        $filter = $filters[FoodIntakeFilter::NAME] ?? null;
        $foodIntakeType = is_string($filter) ? FoodIntakeTypeEnum::tryFrom($filter) : null;
        if (null === $foodIntakeType) {
            throw new BadRequestHttpException('A valid food intake type is required.');
        }
        if (array_key_exists('dateFrom', $filters) || array_key_exists('dateTo', $filters) || array_key_exists('period', $filters)) {
            throw new BadRequestHttpException('Deleting by type accepts a single date only.');
        }
        [$date] = $this->dates->resolve($filters);

        $this->foodIntakeRepository->removeByFilters($user->getId(), $foodIntakeType, $date);
    }
}
