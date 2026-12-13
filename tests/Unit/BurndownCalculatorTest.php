<?php

namespace Tests\Unit;

use App\Services\BurndownCalculator;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class BurndownCalculatorTest extends TestCase
{
    public function test_retrospective_measures_planned_points_and_ignores_completions_after_the_due_date(): void
    {
        $milestone = ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'];
        $issues = [
            ['created_at' => '2026-10-30', 'closed_at' => '2026-11-06', 'labels' => ['SP-5']],
            ['created_at' => '2026-11-02', 'label_events' => [
                ['created_at' => '2026-11-02', 'action' => 'add', 'label' => ['name' => 'SP-3']],
                ['created_at' => '2026-11-05', 'action' => 'add', 'label' => ['name' => 'In MR']],
                ['created_at' => '2026-11-06', 'action' => 'remove', 'label' => ['name' => 'In MR']],
            ]],
            ['created_at' => '2026-11-06', 'labels' => ['SP-8']],
        ];

        $result = (new BurndownCalculator)->retrospective($milestone, $issues, ['In MR']);

        $this->assertSame(['planned' => 5.0, 'completed' => 3.0, 'remaining' => 5.0], $result);
    }

    public function test_health_check_flags_missing_and_conflicting_estimates_and_open_completed_issues(): void
    {
        $missing = ['state' => 'opened', 'labels' => ['SP-invalid', 'in mr']];
        $conflicting = ['state' => 'closed', 'labels' => ['sp-2', 'SP-3.5', 'In MR']];
        $healthy = ['state' => 'opened', 'labels' => ['SP-0']];

        $result = (new BurndownCalculator)->healthCheck([$missing, $conflicting, $healthy], ['In MR']);

        $this->assertSame([
            'missing' => [$missing],
            'conflicting' => [$conflicting],
            'openCompleted' => [$missing],
        ], $result);
    }

    public function test_ideal_line_stays_flat_on_non_workdays_but_actual_progress_is_shown(): void
    {
        CarbonImmutable::setTestNow('2026-11-09');
        $result = (new BurndownCalculator)->calculate(
            ['start_date' => '2026-11-05', 'due_date' => '2026-11-09'],
            [['created_at' => '2026-11-05', 'closed_at' => '2026-11-07', 'state' => 'closed']],
            workdays: [1, 2, 3, 4, 5],
        );

        $this->assertSame([1.0, 0.5, 0.5, 0.5, 0.0], $result['ideal']);
        $this->assertSame([true, true, false, false, true], $result['workingDays']);
        $this->assertSame([1, 1, 0, 0, 0], $result['actual']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_it_reconstructs_daily_scope_and_completed_work(): void
    {
        CarbonImmutable::setTestNow('2026-11-04 12:00:00');
        $milestone = ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'];
        $issues = [
            ['created_at' => '2026-10-30T09:00:00Z', 'closed_at' => '2026-11-03T10:00:00Z', 'state' => 'closed', 'weight' => 3],
            ['created_at' => '2026-11-02T09:00:00Z', 'closed_at' => null, 'state' => 'opened', 'weight' => 2],
        ];

        $result = (new BurndownCalculator)->calculate($milestone, $issues, 'count');

        $this->assertSame(1, $result['initial']);
        $this->assertSame(1, $result['scope_added']);
        $this->assertSame([1, 2, 1, 1, null], $result['actual']);
        $this->assertSame(1, $result['remaining']);
        $this->assertSame([
            [],
            [['issue' => 1, 'events' => ['Issue created']]],
            [['issue' => 0, 'events' => ['Issue closed']]],
            [],
        ], $result['dailyChanges']);
    }

    public function test_it_uses_issue_weights(): void
    {
        CarbonImmutable::setTestNow('2026-11-05');
        $result = (new BurndownCalculator)->calculate(
            ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'],
            [['created_at' => '2026-10-30T09:00:00Z', 'closed_at' => null, 'state' => 'opened', 'weight' => 5]],
            'weight'
        );

        $this->assertSame(5.0, $result['remaining']);
        $this->assertSame(5.0, $result['initial']);
    }

    public function test_story_point_labels_determine_issue_value(): void
    {
        CarbonImmutable::setTestNow('2026-11-05');
        $result = (new BurndownCalculator)->calculate(
            ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'],
            [
                ['created_at' => '2026-10-30T09:00:00Z', 'closed_at' => '2026-11-03T09:00:00Z', 'state' => 'closed', 'labels' => ['backend', 'SP-8']],
                ['created_at' => '2026-10-31T09:00:00Z', 'closed_at' => null, 'state' => 'opened', 'labels' => ['sp-1']],
                ['created_at' => '2026-10-31T09:00:00Z', 'closed_at' => null, 'state' => 'opened', 'labels' => ['no-estimate']],
            ],
            'story_points',
        );

        $this->assertSame(9.0, $result['initial']);
        $this->assertSame(8.0, $result['completed']);
        $this->assertSame(1.0, $result['remaining']);
        $this->assertSame([9.0, 9.0, 1.0, 1.0, 1.0], $result['actual']);
    }

    public function test_it_requires_milestone_dates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new BurndownCalculator)->calculate(['start_date' => null, 'due_date' => null], []);
    }

    public function test_an_overdue_chart_stops_at_the_milestone_due_date(): void
    {
        CarbonImmutable::setTestNow('2026-11-08');
        $result = (new BurndownCalculator)->calculate(
            ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'],
            [['created_at' => '2026-10-30T09:00:00Z', 'closed_at' => '2026-11-07T09:00:00Z', 'state' => 'closed']],
        );

        $this->assertSame(['Nov 1', 'Nov 2', 'Nov 3', 'Nov 4', 'Nov 5'], $result['labels']);
        $this->assertSame([1, 1, 1, 1, 1], $result['actual']);
        $this->assertCount(5, $result['dailyChanges']);
        $this->assertSame(0.0, $result['idealToday']);
    }

    public function test_completion_label_history_updates_the_burndown(): void
    {
        CarbonImmutable::setTestNow('2026-11-05');
        $result = (new BurndownCalculator)->calculate(
            ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'],
            [[
                'created_at' => '2026-10-30T09:00:00Z',
                'closed_at' => null,
                'state' => 'opened',
                'labels' => ['SP-5', 'In MR'],
                'label_events' => [
                    ['action' => 'add', 'label' => ['name' => 'SP-5'], 'created_at' => '2026-11-02T09:00:00Z'],
                    ['action' => 'add', 'label' => ['name' => 'In MR'], 'created_at' => '2026-11-04T09:00:00Z'],
                ],
            ]],
            'story_points',
            ['In MR'],
        );

        $this->assertSame(5.0, $result['initial']);
        $this->assertSame(5.0, $result['completed']);
        $this->assertSame(0, $result['remaining']);
        $this->assertSame(0, $result['scope_added']);
        $this->assertSame([5.0, 5.0, 5.0, 0, 0], $result['actual']);
    }

    public function test_burndown_backdates_only_the_first_estimate_to_issue_creation(): void
    {
        CarbonImmutable::setTestNow('2026-11-05');
        $result = (new BurndownCalculator)->calculate(
            ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'],
            [[
                'created_at' => '2026-11-02',
                'labels' => ['SP-8'],
                'label_events' => [
                    ['action' => 'add', 'label' => ['name' => 'SP-5'], 'created_at' => '2026-11-03'],
                    ['action' => 'remove', 'label' => ['name' => 'SP-5'], 'created_at' => '2026-11-05'],
                    ['action' => 'add', 'label' => ['name' => 'SP-8'], 'created_at' => '2026-11-05'],
                ],
            ]],
            'story_points',
            lineLabels: ['Review'],
        );

        $this->assertSame([0, 5.0, 5.0, 5.0, 8.0], $result['actual']);
        $this->assertSame($result['actual'], $result['labelLines'][0]['values']);
        $this->assertSame([['issue' => 0, 'events' => ['Story points: 0 → 5']]], $result['dailyChanges'][2]);
    }

    public function test_removed_completion_label_returns_work_to_remaining_scope(): void
    {
        CarbonImmutable::setTestNow('2026-11-05');
        $result = (new BurndownCalculator)->calculate(
            ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'],
            [[
                'created_at' => '2026-10-30T09:00:00Z',
                'closed_at' => null,
                'state' => 'opened',
                'labels' => ['SP-2'],
                'label_events' => [
                    ['action' => 'add', 'label' => ['name' => 'SP-2'], 'created_at' => '2026-10-30T09:00:00Z'],
                    ['action' => 'add', 'label' => ['name' => 'In MR'], 'created_at' => '2026-11-03T09:00:00Z'],
                    ['action' => 'remove', 'label' => ['name' => 'In MR'], 'created_at' => '2026-11-05T09:00:00Z'],
                ],
            ]],
            'story_points',
            ['In MR'],
        );

        $this->assertSame(0.0, $result['completed']);
        $this->assertSame(2.0, $result['remaining']);
        $this->assertSame([2.0, 2.0, 0, 0, 2.0], $result['actual']);
        $this->assertSame([['issue' => 0, 'events' => ['Label added: In MR']]], $result['dailyChanges'][2]);
        $this->assertSame([['issue' => 0, 'events' => ['Label removed: In MR']]], $result['dailyChanges'][4]);
    }

    public function test_moving_an_issue_from_in_mr_to_done_does_not_increase_the_in_mr_line(): void
    {
        CarbonImmutable::setTestNow('2026-11-05');
        $result = (new BurndownCalculator)->calculate(
            ['start_date' => '2026-11-01', 'due_date' => '2026-11-05'],
            [[
                'created_at' => '2026-10-30T09:00:00Z',
                'closed_at' => null,
                'state' => 'opened',
                'labels' => ['SP-5', 'Done'],
                'label_events' => [
                    ['action' => 'add', 'label' => ['name' => 'SP-5'], 'created_at' => '2026-10-30T09:00:00Z'],
                    ['action' => 'add', 'label' => ['name' => 'In MR'], 'created_at' => '2026-11-03T09:00:00Z'],
                    ['action' => 'add', 'label' => ['name' => 'Done'], 'created_at' => '2026-11-05T09:00:00Z'],
                    ['action' => 'remove', 'label' => ['name' => 'In MR'], 'created_at' => '2026-11-05T09:00:00Z'],
                ],
            ]],
            'story_points',
            ['Done'],
            lineLabels: ['In MR'],
        );

        $this->assertSame([5.0, 5.0, 5.0, 5.0, 0], $result['actual']);
        $this->assertSame([['label' => 'In MR', 'values' => [5.0, 5.0, 0, 0, 0]]], $result['labelLines']);
    }
}
