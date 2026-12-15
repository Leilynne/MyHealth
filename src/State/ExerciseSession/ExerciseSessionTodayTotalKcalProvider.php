<?php

declare(strict_types=1);

namespace App\State\ExerciseSession;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\ExerciseSessionResource;
use App\Repository\ExerciseSessionRepository;
use App\Security\SecurityHelperTrait;
use App\Time\CalendarDays;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @implements ProviderInterface<ExerciseSessionResource>
 */
readonly class ExerciseSessionTodayTotalKcalProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private CalendarDays $calendarDays,
        private ExerciseSessionRepository $exerciseSessionRepository,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExerciseSessionResource
    {
        $user = $this->getUserStrict();
        $filters = $context['filters'] ?? [];
        if (array_key_exists('dateFrom', $filters) || array_key_exists('dateTo', $filters)) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Use a single date for today-total.');
        }
        [$from, $until] = $this->calendarDays->utcBounds($filters);
        $todayKcal = $this->exerciseSessionRepository->totalKcalBetween($user->getId(), $from, $until);

        $output = new ExerciseSessionResource();
        $output->totalTodayKcal = (int) $todayKcal;

        return $output;
    }
}
