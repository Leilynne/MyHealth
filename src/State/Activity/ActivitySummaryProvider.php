<?php

declare(strict_types=1);

namespace App\State\Activity;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\ActivitySummaryResource;
use App\Repository\ExerciseSessionRepository;
use App\Repository\WatchActivityRecordRepository;
use App\Security\SecurityHelperTrait;
use App\Time\CalendarDays;
use App\WatchActivity\EnergyIntervals;
use Symfony\Bundle\SecurityBundle\Security;

/** @implements ProviderInterface<ActivitySummaryResource> */
final readonly class ActivitySummaryProvider implements ProviderInterface
{
    use SecurityHelperTrait;

    public function __construct(
        private Security $security,
        private CalendarDays $calendarDays,
        private ExerciseSessionRepository $manual,
        private WatchActivityRecordRepository $watch,
    ) {
    }

    private function getSecurity(): Security
    {
        return $this->security;
    }

    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): ActivitySummaryResource {
        $user = $this->getUserStrict()->getId();
        [$from, $until] = $this->calendarDays->resolve($context['filters'] ?? []);
        $days = [];
        $manual = [];
        foreach ($this->manual->activityRows($user, $from, $until) as $row) {
            $date = $row['performedAt']->setTimezone($from->getTimezone())->format('Y-m-d');
            $manual[$date] = ($manual[$date] ?? 0) + $row['kcalPerHour'] * $row['duration'] / 60;
        }
        for ($day = $from; $day < $until; $day = CalendarDays::next($day)) {
            $end = CalendarDays::next($day);
            $startMs = $day->getTimestamp() * 1000;
            $endMs = $end->getTimestamp() * 1000;
            [$energy, $covered] = EnergyIntervals::summarize(
                $this->watch->energyRows(
                    $user,
                    $startMs,
                    $endMs,
                ),
                $startMs,
                $endMs,
            );
            $date = $day->format('Y-m-d');
            $manualKcal = (float) ($manual[$date] ?? 0);
            $days[] = [
                'date' => $date,
                'manualKcal' => $manualKcal,
                'watchTotalKcal' => $energy,
                'totalKcal' => null === $energy && !isset($manual[$date]) ? null : ($energy ?? 0) + $manualKcal,
                'hasWatchData' => null !== $energy,
                'watchCoveredMs' => $covered,
                'dayMs' => $endMs - $startMs,
            ];
        }

        return new ActivitySummaryResource($from->getTimezone()->getName(), $days);
    }
}
