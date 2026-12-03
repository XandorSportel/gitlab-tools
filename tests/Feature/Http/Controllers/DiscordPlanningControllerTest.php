<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\PlanningIssue;
use App\Models\PlanningTask;
use App\Models\User;
use App\Services\PlanningSprint;
use Database\Seeders\PlanningPermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DiscordPlanningControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DiscordUser = '123456789012345678';

    public function test_it_lists_at_most_ten_issues_per_page_and_finds_an_issue_by_its_project_number(): void
    {
        $this->configureBot();
        $issues = array_map(fn (int $number): array => [
            'id' => 1000 + $number, 'iid' => $number, 'title' => 'Issue '.$number,
        ], range(21, 30));

        Http::fake([
            'https://gitlab.example/api/v4/projects/99/issues?*' => Http::response($issues, 200, ['X-Next-Page' => '3']),
            'https://gitlab.example/api/v4/projects/99/issues/21' => Http::response($issues[0]),
            'https://gitlab.example/api/v4/projects/99/issues/22' => Http::response([], 404),
        ]);

        $issue = PlanningIssue::factory()->create([
            'gitlab_instance' => app(PlanningSprint::class)->instance(),
            'gitlab_issue_id' => 1021,
        ]);
        PlanningTask::factory()->for($issue, 'issue')->create(['title' => 'Local task']);

        $this->getJson('/api/v1/discord/issues?page=2')
            ->assertOk()->assertJsonCount(10, 'issues')->assertJsonPath('hasNext', true);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'per_page=10')
            && str_contains($request->url(), 'page=2'));

        $this->getJson('/api/v1/discord/issues/21')->assertOk()
            ->assertJsonPath('issue.number', 21)
            ->assertJsonPath('tasks.0.title', 'Local task')
            ->assertJsonPath('canComplete', false);
        $this->getJson('/api/v1/discord/issues/22')->assertNotFound();
    }

    public function test_it_looks_up_issues_without_authentication_and_reports_unavailable_numbers(): void
    {
        $this->configureGitLab();
        $gitlab = 'https://gitlab.example/api/v4/projects/99/issues';
        Http::preventStrayRequests();
        Http::fake([
            $gitlab.'?*' => Http::response([
                ['iid' => 21, 'title' => 'First story', 'web_url' => $gitlab.'/21', 'description' => "## Achtergrond\n\nAlleen context."],
                [
                    'iid' => 22,
                    'title' => 'Second story',
                    'web_url' => $gitlab.'/22',
                    'description' => "## User Story\r\n\r\nAls gebruiker ...\r\n\r\n## Acceptatiecriteria\r\n\r\n- [ ] Een criterium.",
                ],
                ['iid' => 23, 'title' => 'Confidential story', 'confidential' => true],
            ]),
        ]);

        $this->getJson('/api/v1/issues/lookup?ids=22&99&21&23')
            ->assertOk()
            ->assertExactJson([
                'issues' => [
                    ['number' => 22, 'title' => 'Second story', 'url' => $gitlab.'/22', 'description' => 'Als gebruiker ...'],
                    ['number' => 21, 'title' => 'First story', 'url' => $gitlab.'/21', 'description' => null],
                ],
                'missing' => [99, 23],
            ]);

        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['iids'] === ['22', '99', '21', '23'] && $query['confidential'] === 'false';
        });
    }

    public function test_issue_lookup_requires_valid_issue_numbers(): void
    {
        Http::fake();

        $this->getJson('/api/v1/issues/lookup')->assertUnprocessable()
            ->assertJsonValidationErrors('ids');
        $this->getJson('/api/v1/issues/lookup?numbers[]=112')->assertUnprocessable()
            ->assertJsonValidationErrors('ids');
        $this->getJson('/api/v1/issues/lookup?ids=0')->assertUnprocessable()
            ->assertJsonValidationErrors('ids.0');
        $this->getJson('/api/v1/issues/lookup?ids=112&112')->assertUnprocessable()
            ->assertJsonValidationErrors('ids.1');

        Http::assertNothingSent();
    }

    public function test_it_requires_bot_authentication_and_planning_permissions(): void
    {
        $user = $this->configureBot();
        $this->withToken('invalid')->getJson('/api/v1/discord/issues')->assertUnauthorized();
        $this->withToken('test-token')->withHeader('X-Discord-User', '987654321098765432')
            ->getJson('/api/v1/discord/issues')->assertForbidden()
            ->assertJsonPath('code', 'discord_account_not_linked');
        $this->withHeader('X-Discord-User', self::DiscordUser)
            ->patchJson('/api/v1/discord/issues/21/tasks', ['tasks' => [1]])->assertForbidden();

        $user->revokePermissionTo('view planning');
        $this->getJson('/api/v1/discord/issues')->assertForbidden()
            ->assertJsonMissingPath('code');
    }

    public function test_it_completes_only_tasks_belonging_to_the_requested_issue(): void
    {
        $this->configureBot()->givePermissionTo('edit planning tasks');
        Http::fake([
            'https://gitlab.example/api/v4/projects/99/issues/21' => Http::response(['id' => 1021, 'iid' => 21, 'title' => 'Issue']),
        ]);

        $issue = PlanningIssue::factory()->create([
            'gitlab_instance' => app(PlanningSprint::class)->instance(),
            'gitlab_issue_id' => 1021,
        ]);
        $task = PlanningTask::factory()->for($issue, 'issue')->create();
        $unrelated = PlanningTask::factory()->create();
        $endpoint = '/api/v1/discord/issues/21/tasks';

        $this->patchJson($endpoint, ['tasks' => [(string) $task->id, (string) $unrelated->id]])->assertNotFound();
        $this->assertNull($task->fresh()->completed_at);

        $this->patchJson($endpoint, ['tasks' => [(string) $task->id]])->assertOk();
        $completedAt = $task->fresh()->completed_at;
        $this->assertNotNull($completedAt);
        $this->assertNull($unrelated->fresh()->completed_at);

        $this->travel(1)->minute();
        $this->patchJson($endpoint, ['tasks' => [(string) $task->id]])->assertOk();
        $this->assertEquals($completedAt, $task->fresh()->completed_at);
        $this->patchJson($endpoint, ['tasks' => [(string) $task->id, (string) $unrelated->id], 'completed' => false])
            ->assertNotFound();
        $this->assertEquals($completedAt, $task->fresh()->completed_at);

        $this->patchJson($endpoint, ['tasks' => [(string) $task->id], 'completed' => false])
            ->assertOk()->assertJsonPath('completed', false);
        $this->assertNull($task->fresh()->completed_at);
        Http::assertSent(fn ($request): bool => $request->method() === 'GET');
    }

    public function test_bot_can_create_tasks_with_the_linked_user_as_creator(): void
    {
        $user = $this->configureBot();
        $endpoint = '/api/v1/discord/issues/21/tasks';
        $this->postJson($endpoint, ['title' => 'Review'])->assertForbidden();
        $user->givePermissionTo('create planning tasks');

        Http::fake([
            'https://gitlab.example/api/v4/projects/99/issues/21' => Http::response(['id' => 1021, 'iid' => 21, 'title' => 'Issue']),
        ]);

        $this->postJson($endpoint, ['title' => ' '])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->postJson($endpoint, ['title' => 'Review', 'description' => 'Check the plan'])->assertCreated()
            ->assertJsonPath('data.title', 'Review');

        $task = PlanningTask::query()->sole();
        $this->assertSame($user->id, $task->created_by);
        $this->assertSame('Check the plan', $task->description);
        $this->assertEquals(1021, $task->issue->gitlab_issue_id);
        Http::assertSentCount(1);
    }

    public function test_bot_can_only_delete_tasks_from_the_requested_issue_with_permission(): void
    {
        $user = $this->configureBot();
        Http::fake([
            'https://gitlab.example/api/v4/projects/99/issues/21' => Http::response(['id' => 1021, 'iid' => 21, 'title' => 'Issue']),
        ]);
        $issue = PlanningIssue::factory()->create([
            'gitlab_instance' => app(PlanningSprint::class)->instance(),
            'gitlab_issue_id' => 1021,
        ]);
        $task = PlanningTask::factory()->for($issue, 'issue')->create();
        $otherTask = PlanningTask::factory()->create();
        $endpoint = '/api/v1/discord/issues/21/tasks/';

        $this->deleteJson($endpoint.$task->id)->assertForbidden();
        $user->givePermissionTo('delete planning tasks');
        $this->deleteJson($endpoint.$otherTask->id)->assertNotFound();
        $this->deleteJson($endpoint.$task->id)->assertOk()->assertJsonPath('deleted', true);
        $this->assertModelMissing($task);
        $this->assertModelExists($otherTask);
    }

    private function configureBot(): User
    {
        $this->seed(PlanningPermissionSeeder::class);
        $user = User::factory()->create()->givePermissionTo('view planning');
        $user->forceFill(['discord_user_id' => self::DiscordUser])->save();
        config(['services.discord.token' => 'test-token']);
        $this->configureGitLab();
        $this->withToken('test-token')->withHeader('X-Discord-User', self::DiscordUser);

        return $user;
    }

    private function configureGitLab(): void
    {
        config([
            'services.gitlab.url' => 'https://gitlab.example',
            'services.gitlab.project' => 99,
            'services.gitlab.token' => 'gitlab-token',
        ]);
    }
}
