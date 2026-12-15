<?php

declare(strict_types=1);

namespace App\WatchActivity;

/** Select the newest source version for every overlapping instant, never sum duplicate phones. */
final class EnergyIntervals
{
    /** @return array{?float, int} */
    public static function summarize(array $records, int $from, int $to): array
    {
        $events = [];
        $rates = [];
        $priorities = [];
        foreach ($records as $index => $r) {
            $start = max($from, (int) $r['startMs']);
            $end = min($to, (int) $r['endMs']);
            if ($start >= $end) {
                continue;
            }
            $events[$start]['start'][] = $index;
            $events[$end]['end'][] = $index;
            $rates[$index] = (float) $r['energyKcal'] / ((int) $r['endMs'] - (int) $r['startMs']);
            $priorities[$index] = [(int) $r['modifiedMs'], (int) $r['sequence'], (int) $r['id']];
        }
        if (!$events) {
            return [null, 0];
        }
        ksort($events, SORT_NUMERIC);
        $heap = new \SplPriorityQueue();
        $heap->setExtractFlags(\SplPriorityQueue::EXTR_DATA);
        $active = [];
        $previous = null;
        $energy = 0.0;
        $covered = 0;
        foreach ($events as $time => $changes) {
            while (!$heap->isEmpty() && !isset($active[$heap->top()])) {
                $heap->extract();
            }
            if (null !== $previous && !$heap->isEmpty()) {
                $duration = $time - $previous;
                $covered += $duration;
                $energy += $rates[$heap->top()] * $duration;
            }
            foreach ($changes['end'] ?? [] as $index) {
                unset($active[$index]);
            }
            foreach ($changes['start'] ?? [] as $index) {
                $active[$index] = true;
                $heap->insert($index, $priorities[$index]);
            }
            $previous = $time;
        }

        // An interval crossing midnight is allocated proportionally to elapsed time.
        return [$energy, $covered];
    }
}
