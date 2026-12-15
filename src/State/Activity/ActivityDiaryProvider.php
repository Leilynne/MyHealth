<?php

declare(strict_types=1);

namespace App\State\Activity;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\ActivityDiaryResource;
use App\Repository\ExerciseSessionRepository;
use App\Repository\WatchActivityRecordRepository;
use App\Security\SecurityHelperTrait;
use App\Time\CalendarDays;
use App\WatchActivity\ActivityQuery;
use Symfony\Bundle\SecurityBundle\Security;

/** @implements ProviderInterface<ActivityDiaryResource> */
final readonly class ActivityDiaryProvider implements ProviderInterface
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
    ): ActivityDiaryResource {
        $user = $this->getUserStrict()->getId();
        $filters = $context['filters'] ?? [];
        [$from, $to] = $this->calendarDays->resolve($filters);
        $page = ActivityQuery::number($filters, 'page', 1, 1000);
        $size = ActivityQuery::number($filters, 'itemsPerPage', 30, 100);
        $offset = ($page - 1) * $size;
        $limit = $offset + $size;
        // Merge the bounded prefixes of two ORM queries. Workouts are sparse, unlike heart-rate samples.
        $rows = [];
        foreach ($this->manual->activityRows($user, $from, $to, $limit) as $r) {
            $start = $r['performedAt']->getTimestamp() * 1000;
            $rows[] = [
                'id' => $r['id'],
                'source' => 'manual',
                'sourcePackage' => null,
                'name' => $r['name'],
                'exerciseType' => null,
                'startMs' => $start,
                'endMs' => $start + $r['duration'] * 60000,
                'durationSeconds' => $r['duration'] * 60,
                'calories' => (float) $r['kcalPerHour'] * $r['duration'] / 60,
            ];
        }
        foreach ($this->watch->workoutRows(
            $user,
            $from->getTimestamp() * 1000,
            $to->getTimestamp() * 1000,
            $limit,
        ) as $r) {
            $rows[] = [
                'id' => $r['id'],
                'source' => 'watch',
                'sourcePackage' => $r['sourcePackage'],
                'name' => $r['title'],
                'exerciseType' => $r['exerciseType'],
                'startMs' => $r['startMs'],
                'endMs' => $r['endMs'],
                'durationSeconds' => (int) (($r['endMs'] - $r['startMs']) / 1000),
                'calories' => null,
            ];
        }
        usort(
            $rows,
            static fn (array $a, array $b): int => [
                $b['startMs'],
                $b['source'],
                $b['id'],
            ] <=> [
                $a['startMs'],
                $a['source'],
                $a['id'],
            ],
        );
        $total = $this->manual->activityCount($user, $from, $to)
            + $this->watch->workoutCount($user, $from->getTimestamp() * 1000, $to->getTimestamp() * 1000);

        return new ActivityDiaryResource(array_slice($rows, $offset, $size), $total, $page, $size);
    }
}
