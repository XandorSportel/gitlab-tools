<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

class BurndownCalculator
{
    private const string STORY_POINT_LABEL = '/^SP-(\d+(?:\.\d+)?)$/i';

    /** @return array{planned: float, completed: float, remaining: float} */
    public function retrospective(array $milestone, array $issues, array $completedLabels): array
    {
        $start = $this->date($milestone['start_date'] ?? null, 'The milestone needs a start date.');
        $due = $this->date($milestone['due_date'] ?? null, 'The milestone needs a due date.');
        $planned = $completed = $remaining = 0.0;

        foreach ($issues as $issue) {
            $created = CarbonImmutable::parse($issue['created_at'])->startOfDay();
            if ($created->gt($due)) {
                continue;
            }
            if ($created->lte($start)) {
                $planned += $this->valueAtDate($issue, 'story_points', $start);
            }

            $points = $this->valueAtDate($issue, 'story_points', $due);
            if ($this->isCompletedAt($issue, $due, $completedLabels)) {
                $completed += $points;
            } else {
                $remaining += $points;
            }
        }

        return compact('planned', 'completed', 'remaining');
    }

    /**
     * @return array<int|string, array{name: string, points: float, issues: list<array{iid: int, title: string, web_url: string, points: float, completedOn: ?string, sharedWith: list<string>}>}>
     */
    public function completedByAssignee(array $issues, array $completedLabels, ?CarbonImmutable $asOf = null): array
    {
        $groups = [];

        foreach ($issues as $issue) {
            if ($asOf === null) {
                $completed = $this->isCompleted($issue, $completedLabels);
            } else {
                $completed = CarbonImmutable::parse($issue['created_at'])->startOfDay()->lte($asOf)
                    && $this->isCompletedAt($issue, $asOf, $completedLabels);
            }

            if (! $completed) {
                continue;
            }

            $assignees = $issue['assignees'] ?? (isset($issue['assignee']) ? [$issue['assignee']] : []);
            [$key, $name] = match (count($assignees)) {
                0 => ['unassigned', 'Unassigned'],
                1 => [$assignees[0]['id'], $assignees[0]['name']],
                default => ['shared', 'Shared'],
            };
            $points = $asOf === null
                ? $this->value($issue, 'story_points')
                : $this->valueAtDate($issue, 'story_points', $asOf);

            $groups[$key] ??= ['name' => $name, 'points' => 0.0, 'issues' => []];
            $groups[$key]['points'] += $points;
            $groups[$key]['issues'][] = [
                'iid' => $issue['iid'],
                'title' => $issue['title'],
                'web_url' => $issue['web_url'],
                'points' => $points,
                'completedOn' => $this->completedOn($issue, $completedLabels, $asOf),
                'sharedWith' => $key === 'shared' ? array_column($assignees, 'name') : [],
            ];
        }

        uksort($groups, fn (int|string $first, int|string $second): int => is_string($first) <=> is_string($second)
            ?: strnatcasecmp($groups[$first]['name'], $groups[$second]['name'])
            ?: $first <=> $second);

        return $groups;
    }

    /** @param list<string> $completedLabels */
    private function completedOn(array $issue, array $completedLabels, ?CarbonImmutable $asOf): ?string
    {
        $completedLabels = array_map(mb_strtolower(...), $completedLabels);
        $currentLabels = array_map(mb_strtolower(...), $issue['labels'] ?? []);
        $dates = [];

        foreach ($issue['label_events'] ?? [] as $event) {
            $label = mb_strtolower($event['label']['name'] ?? '');
            if (! in_array($label, $completedLabels, true) || ($asOf === null && ! in_array($label, $currentLabels, true))) {
                continue;
            }

            $date = CarbonImmutable::parse($event['created_at'])->startOfDay();
            if ($asOf !== null && $date->gt($asOf)) {
                continue;
            }

            if ($event['action'] === 'add') {
                $dates[$label] = $date->toDateString();
            } elseif ($event['action'] === 'remove') {
                unset($dates[$label]);
            }
        }

        if (isset($issue['closed_at']) && ($asOf !== null || ($issue['state'] ?? null) === 'closed')) {
            $closedOn = CarbonImmutable::parse($issue['closed_at'])->startOfDay();
            if ($asOf === null || $closedOn->lte($asOf)) {
                $dates[] = $closedOn->toDateString();
            }
        }

        return $dates === [] ? null : min($dates);
    }

    public function openIssuesByAssignee(array $issues, array $openIssueLabels, array $completedLabels): array
    {
        $openIssues = [];

        foreach ($issues as $issue) {
            $labels = $issue['labels'] ?? [];
            $matchingLabels = array_filter($openIssueLabels, fn (string $label): bool => $this->hasLabel($labels, [$label]));

            if ($matchingLabels === [] || $this->isCompleted($issue, $completedLabels)) {
                continue;
            }

            $assignees = $issue['assignees'] ?? (isset($issue['assignee']) ? [$issue['assignee']] : []);
            $issueLink = [
                'iid' => $issue['iid'],
                'title' => $issue['title'],
                'web_url' => $issue['web_url'],
            ];
            $points = $this->storyPoints($labels);

            foreach ($assignees ?: [['id' => 'unassigned', 'name' => 'Unassigned']] as $assignee) {
                $key = $assignee['id'] ?? $assignee['name'];
                $openIssues[$key] ??= ['name' => $assignee['name'], 'count' => 0, 'points' => 0.0, 'labels' => []];
                $openIssues[$key]['count']++;
                $openIssues[$key]['points'] += $points;

                foreach ($matchingLabels as $label) {
                    $openIssues[$key]['labels'][$label][] = $issueLink;
                }
            }
        }

        return $openIssues;
    }

    /** @return array{missing: list<array>, conflicting: list<array>, openCompleted: list<array>} */
    public function healthCheck(array $issues, array $completedLabels): array
    {
        $missing = $conflicting = $openCompleted = [];

        foreach ($issues as $issue) {
            $labels = $issue['labels'] ?? [];
            $pointLabels = preg_grep(self::STORY_POINT_LABEL, $labels);

            if ($pointLabels === []) {
                $missing[] = $issue;
            } elseif (count($pointLabels) > 1) {
                $conflicting[] = $issue;
            }

            if (($issue['state'] ?? 'opened') !== 'closed' && $this->hasLabel($labels, $completedLabels)) {
                $openCompleted[] = $issue;
            }
        }

        return compact('missing', 'conflicting', 'openCompleted');
    }

    /**
     * @param  array<int, string>  $completedLabels
     * @param  list<int>  $workdays
     * @param  list<string>  $lineLabels
     * @param  list<string>  $daysOff
     */
    public function calculate(array $milestone, array $issues, string $metric = 'count', array $completedLabels = [], array $workdays = [1, 2, 3, 4, 5, 6, 7], array $lineLabels = [], array $daysOff = []): array
    {
        $start = $this->date($milestone['start_date'] ?? null, 'The milestone needs a start date.');
        $due = $this->date($milestone['due_date'] ?? null, 'The milestone needs a due date.');
        if ($due->lt($start)) {
            throw new InvalidArgumentException('The milestone due date is before its start date.');
        }

        $today = CarbonImmutable::today();
        $chartIssues = $metric === 'story_points'
            ? array_map($this->backdateFirstEstimate(...), $issues)
            : $issues;
        $totalAtEnd = array_sum(array_map(fn (array $issue) => $this->value($issue, $metric), $issues));
        $initial = array_sum(array_map(
            fn (array $issue) => CarbonImmutable::parse($issue['created_at'])->startOfDay()->lte($start)
                ? $this->valueAtDate($issue, $metric, $start)
                : 0,
            $chartIssues
        ));

        $labels = $actual = $ideal = $dailyChanges = $workingDays = [];
        $labelLines = array_map(fn (string $label): array => ['label' => $label, 'values' => []], $lineLabels);
        $daysOffByDate = array_fill_keys($daysOff, true);
        $isWorkday = fn (CarbonImmutable $date): bool => in_array($date->dayOfWeekIso, $workdays, true)
            && ! isset($daysOffByDate[$date->toDateString()]);
        $plannedWorkdays = 0;
        for ($date = $start->addDay(); $date->lte($due); $date = $date->addDay()) {
            if ($isWorkday($date)) {
                $plannedWorkdays++;
            }
        }

        $elapsedWorkdays = 0;
        for ($date = $start; $date->lte($due); $date = $date->addDay()) {
            $isWorkingDay = $isWorkday($date);
            $workingDays[] = $isWorkingDay;
            if ($date->gt($start) && $date->lte($due) && $isWorkingDay) {
                $elapsedWorkdays++;
            }

            $labels[] = $date->format('M j');
            $ideal[] = $date->gte($due)
                ? 0.0
                : round($initial * (1 - $elapsedWorkdays / max(1, $plannedWorkdays)), 2);
            $day = count($actual);
            foreach ($lineLabels as $key => $label) {
                $labelLines[$key]['values'][] = $date->gt($today) ? null : 0;
            }
            if ($date->gt($today)) {
                $actual[] = null;

                continue;
            }

            $previousDate = $date->subDay();
            $remainingOnDate = 0;
            $changes = [];
            foreach ($issues as $index => $issue) {
                $created = CarbonImmutable::parse($issue['created_at'])->startOfDay();
                if ($created->gt($date)) {
                    continue;
                }

                $issueLabels = $this->labelsAt($issue, $date);
                if (! $this->isClosedAt($issue, $date) && ! $this->hasLabel($issueLabels, $completedLabels)) {
                    $value = $this->valueAtDate($chartIssues[$index], $metric, $date);
                    $remainingOnDate += $value;
                    foreach ($lineLabels as $key => $label) {
                        if (! $this->hasLabel($issueLabels, [$label])) {
                            $labelLines[$key]['values'][$day] += $value;
                        }
                    }
                }
                $events = $this->dailyIssueChanges($issue, $issueLabels, $date, $previousDate, $created, $completedLabels);
                if ($events !== []) {
                    $changes[] = ['issue' => $index, 'events' => $events];
                }
            }
            $actual[] = $remainingOnDate;
            $dailyChanges[] = $changes;
        }

        $remaining = array_sum(array_map(
            fn (array $issue) => $this->isCompleted($issue, $completedLabels) ? 0 : $this->value($issue, $metric),
            $issues,
        ));

        return compact('labels', 'labelLines', 'actual', 'ideal', 'dailyChanges', 'workingDays') + [
            'idealToday' => $ideal[count($dailyChanges) - 1] ?? null,
            'initial' => $initial,
            'total' => $totalAtEnd,
            'remaining' => $remaining,
            'completed' => $totalAtEnd - $remaining,
            'scope_added' => max(0, $totalAtEnd - $initial),
            'metric' => $metric,
        ];
    }

    private function backdateFirstEstimate(array $issue): array
    {
        foreach ($issue['label_events'] ?? [] as $index => $event) {
            if ($event['action'] === 'add' && preg_match(self::STORY_POINT_LABEL, $event['label']['name'] ?? '')) {
                $issue['label_events'][$index]['created_at'] = $issue['created_at'];

                break;
            }
        }

        return $issue;
    }

    /** @return list<string> */
    private function dailyIssueChanges(array $issue, array $labels, CarbonImmutable $date, CarbonImmutable $previousDate, CarbonImmutable $created, array $completedLabels): array
    {
        $events = [];
        $previousLabels = $created->eq($date) ? [] : $this->labelsAt($issue, $previousDate);

        if ($created->eq($date)) {
            $events[] = 'Issue created';
        }
        if (isset($issue['closed_at']) && CarbonImmutable::parse($issue['closed_at'])->startOfDay()->eq($date)) {
            $events[] = 'Issue closed';
        }
        foreach ($completedLabels as $label) {
            $wasApplied = $this->hasLabel($previousLabels, [$label]);
            $isApplied = $this->hasLabel($labels, [$label]);
            if ($wasApplied !== $isApplied) {
                $events[] = ($isApplied ? 'Label added: ' : 'Label removed: ').$label;
            }
        }
        $previousPoints = $this->storyPoints($previousLabels);
        $points = $this->storyPoints($labels);
        if ($previousPoints !== $points) {
            $events[] = "Story points: {$previousPoints} → {$points}";
        }

        return $events;
    }

    private function value(array $issue, string $metric): int|float
    {
        if ($metric === 'weight') {
            return (float) ($issue['weight'] ?? 0);
        }

        if ($metric === 'story_points') {
            return $this->storyPoints($issue['labels'] ?? []);
        }

        return 1;
    }

    private function valueAtDate(array $issue, string $metric, CarbonImmutable $date): int|float
    {
        if ($metric !== 'story_points') {
            return $this->value($issue, $metric);
        }

        return $this->storyPoints($this->labelsAt($issue, $date));
    }

    /**
     * @param  array<int, string>  $completedLabels
     */
    private function isCompleted(array $issue, array $completedLabels): bool
    {
        return ($issue['state'] ?? 'opened') === 'closed'
            || $this->hasLabel($issue['labels'] ?? [], $completedLabels);
    }

    /**
     * @param  array<int, string>  $completedLabels
     */
    private function isCompletedAt(array $issue, CarbonImmutable $date, array $completedLabels): bool
    {
        return $this->isClosedAt($issue, $date)
            || $this->hasLabel($this->labelsAt($issue, $date), $completedLabels);
    }

    private function isClosedAt(array $issue, CarbonImmutable $date): bool
    {
        return isset($issue['closed_at']) && CarbonImmutable::parse($issue['closed_at'])->startOfDay()->lte($date);
    }

    /**
     * @return array<int, string>
     */
    private function labelsAt(array $issue, CarbonImmutable $date): array
    {
        if (! array_key_exists('label_events', $issue)) {
            return $issue['labels'] ?? [];
        }

        $labels = [];

        foreach ($issue['label_events'] as $event) {
            if (CarbonImmutable::parse($event['created_at'])->startOfDay()->gt($date)) {
                continue;
            }

            $label = $event['label']['name'] ?? null;
            if (! $label) {
                continue;
            }

            if ($event['action'] === 'add') {
                $labels[mb_strtolower($label)] = $label;
            } elseif ($event['action'] === 'remove') {
                unset($labels[mb_strtolower($label)]);
            }
        }

        return array_values($labels);
    }

    /**
     * @param  array<int, string>  $labels
     * @param  array<int, string>  $expectedLabels
     */
    private function hasLabel(array $labels, array $expectedLabels): bool
    {
        $normalizedLabels = array_map(mb_strtolower(...), $labels);

        foreach ($expectedLabels as $expectedLabel) {
            if (in_array(mb_strtolower($expectedLabel), $normalizedLabels, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $labels
     */
    public function storyPoints(array $labels): float
    {
        foreach ($labels as $label) {
            if (preg_match(self::STORY_POINT_LABEL, $label, $matches) === 1) {
                return (float) $matches[1];
            }
        }

        return 0.0;
    }

    private function date(?string $value, string $message): CarbonImmutable
    {
        if (! $value) {
            throw new InvalidArgumentException($message);
        }

        return CarbonImmutable::parse($value)->startOfDay();
    }
}
