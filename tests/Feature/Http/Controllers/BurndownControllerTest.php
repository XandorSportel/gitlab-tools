<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BurndownControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_burndown_shows_completed_issues_by_assignee_during_a_sprint(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 25)->setTime(12, 0));
        $this->fakeGitLabSprint('2026-11-24', '2026-11-24');

        $this->actingAs(User::factory()->create([
            'burndown_line_labels' => ['Other'],
            'burndown_open_issue_labels' => ['Doing', 'Review'],
        ]))
            ->get(route('burndown.show', ['milestone' => 10]))
            ->assertOk()
            ->assertSeeTextInOrder(['Completed by assignee', 'Alex', '1 issue', '5 story points', 'Assigned story', 'Completed on 2026-11-22'])
            ->assertSeeTextInOrder(['Shared', '1 issue', '0 story points', 'Shared fix', 'Completed on 2026-11-23', 'Alex, Sam'])
            ->assertSeeTextInOrder(['Unassigned', '1 issue', '2.5 story points', 'Unassigned fix', 'Completed on 2026-11-24'])
            ->assertSeeTextInOrder(['Completed by assignee', 'Open issues by assignee', 'Alex', '2 issues', '5.5 story points', 'Doing', 'Draft story', 'Review', 'Draft story', 'Draft plan', 'Sam', '1 issue', '3 story points', 'Doing', 'Draft story', 'Review', 'Draft story', 'Unassigned', '1 issue', '0 story points', 'Review', 'Draft fix'])
            ->assertDontSeeHtml('<details open')
            ->assertViewHas('openIssuesByAssignee', function (array $groups): bool {
                $issueIdsByAssigneeAndLabel = [];

                foreach ($groups as $group) {
                    $issueIdsByAssigneeAndLabel[$group['name']] = array_map(fn (array $issues): array => array_column($issues, 'iid'), $group['labels']);
                }

                return $issueIdsByAssigneeAndLabel === [
                    'Alex' => ['Doing' => [4], 'Review' => [4, 7]],
                    'Sam' => ['Doing' => [4], 'Review' => [4]],
                    'Unassigned' => ['Review' => [5]],
                ];
            });
    }

    public function test_retrospective_shows_only_work_completed_by_the_milestone_due_date(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(12, 0));
        $this->fakeGitLabSprint('2026-11-28', '2026-11-27');

        $response = $this->actingAs(User::factory()->create())
            ->get(route('retrospective.index', ['milestones' => [10]]))
            ->assertOk()
            ->assertSeeTextInOrder(['Completed by assignee', 'Sprint fixture', 'Alex', '1 issue', '3 story points', 'Assigned story'])
            ->assertSeeText('Shared fix')
            ->assertDontSeeText('Unassigned fix');

        $row = $response->viewData('rows')[0];
        $this->assertSame(3.0, $row['points']['completed']);
        $this->assertSame([1, 'shared'], array_keys($row['completedByAssignee']));
    }

    public function test_retrospective_compares_all_past_milestones_or_a_selection_larger_than_three(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 30)->setTime(12, 0));
        $this->withoutVite();
        config([
            'services.gitlab.url' => 'https://gitlab.example.com',
            'services.gitlab.project' => '123',
            'services.gitlab.token' => 'testing',
        ]);
        $project = 'https://gitlab.example.com/api/v4/projects/123';
        $pastIds = [10, 11, 12, 13];
        $milestones = array_map(fn (int $id): array => [
            'id' => $id,
            'title' => 'Sprint '.$id,
            'start_date' => '2026-11-20',
            'due_date' => '2026-11-26',
        ], $pastIds);
        $milestones[] = ['id' => 14, 'title' => 'Future sprint', 'start_date' => '2026-12-01', 'due_date' => '2026-12-08'];
        $responses = [$project.'/milestones?*' => Http::response($milestones)];
        foreach ($pastIds as $id) {
            $responses[$project.'/milestones/'.$id.'/issues?*'] = Http::response([]);
        }
        Http::preventStrayRequests();
        Http::fake($responses);
        $this->actingAs(User::factory()->create());

        foreach ([['all' => 1], ['milestones' => $pastIds]] as $query) {
            $response = $this->get(route('retrospective.index', $query))
                ->assertOk()
                ->assertSeeText('Compare all past milestones')
                ->assertDontSeeText('Future sprint')
                ->assertViewHas('selected', $pastIds);

            $this->assertSame($pastIds, array_column(array_column($response->viewData('rows'), 'milestone'), 'id'));
        }
    }

    private function fakeGitLabSprint(string $closedAt, string $estimateChangedAt): void
    {
        $this->withoutVite();
        config([
            'services.gitlab.url' => 'https://gitlab.example.com',
            'services.gitlab.project' => '123',
            'services.gitlab.token' => 'testing',
            'services.gitlab.completed_labels' => ['Done'],
            'services.gitlab.ignored_issue_labels' => [],
        ]);

        $project = 'https://gitlab.example.com/api/v4/projects/123';
        $milestone = ['id' => 10, 'title' => 'Sprint fixture', 'start_date' => '2026-11-20', 'due_date' => '2026-11-26'];
        $alex = ['id' => 1, 'name' => 'Alex'];
        $sam = ['id' => 2, 'name' => 'Sam'];
        $issues = [
            ['iid' => 1, 'title' => 'Assigned story', 'state' => 'opened', 'labels' => ['SP-5', 'Done', 'Doing'], 'assignees' => [$alex]],
            ['iid' => 2, 'title' => 'Shared fix', 'state' => 'closed', 'closed_at' => '2026-11-23', 'labels' => ['Doing'], 'assignees' => [$alex, $sam]],
            ['iid' => 3, 'title' => 'Unassigned fix', 'state' => 'closed', 'closed_at' => $closedAt, 'labels' => ['SP-2.5']],
            ['iid' => 4, 'title' => 'Draft story', 'state' => 'opened', 'labels' => ['doing', 'Review', 'SP-3'], 'assignees' => [$alex, $sam]],
            ['iid' => 5, 'title' => 'Draft fix', 'state' => 'opened', 'labels' => ['Review']],
            ['iid' => 6, 'title' => 'Untracked story', 'state' => 'opened', 'labels' => ['Other']],
            ['iid' => 7, 'title' => 'Draft plan', 'state' => 'opened', 'labels' => ['Review', 'SP-2.5'], 'assignees' => [$alex]],
        ];

        Http::preventStrayRequests();
        Http::fake([
            $project.'/milestones?*' => Http::response([$milestone]),
            $project.'/milestones/10' => Http::response($milestone),
            $project.'/milestones/10/issues?*' => Http::response(array_map(
                fn (array $issue): array => $issue + ['created_at' => '2026-11-20', 'web_url' => 'https://gitlab.example.com/issues/'.$issue['iid']],
                $issues,
            )),
            $project.'/issues/1/resource_label_events?*' => Http::response([
                ['created_at' => '2026-11-20', 'action' => 'add', 'label' => ['name' => 'SP-3']],
                ['created_at' => '2026-11-22', 'action' => 'add', 'label' => ['name' => 'Done']],
                ['created_at' => $estimateChangedAt, 'action' => 'remove', 'label' => ['name' => 'SP-3']],
                ['created_at' => $estimateChangedAt, 'action' => 'add', 'label' => ['name' => 'SP-5']],
            ]),
            $project.'/issues/2/resource_label_events?*' => Http::response([]),
            $project.'/issues/3/resource_label_events?*' => Http::response([
                ['created_at' => '2026-11-20', 'action' => 'add', 'label' => ['name' => 'SP-2.5']],
            ]),
            $project.'/issues/4/resource_label_events?*' => Http::response([]),
            $project.'/issues/5/resource_label_events?*' => Http::response([]),
            $project.'/issues/6/resource_label_events?*' => Http::response([]),
            $project.'/issues/7/resource_label_events?*' => Http::response([]),
        ]);
    }
}
