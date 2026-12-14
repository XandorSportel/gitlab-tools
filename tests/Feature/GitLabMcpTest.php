<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class GitLabMcpTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_connection_requires_a_personal_token_and_supports_replacement_and_revocation(): void
    {
        $this->withoutVite();
        $this->get(route('settings.mcp.show'))->assertRedirect(route('login'));
        $this->rpc('tools/list')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user);
        $this->rpc('tools/list')->assertUnauthorized();
        $this->get(route('settings'))->assertSee(route('settings.mcp.show'));
        $this->post(route('settings.mcp.store'), ['current_password' => 'incorrect'])
            ->assertSessionHasErrors('current_password');

        $created = $this->post(route('settings.mcp.store'), ['current_password' => 'password'])
            ->assertOk()->assertSee(route('api.mcp'));
        $token = $created->viewData('token');
        $this->assertSame(hash('sha256', $token), $user->fresh()->mcp_token_hash);
        $this->get(route('settings.mcp.show'))->assertDontSee($token);

        $this->rpc('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Test client', 'version' => '1']], $token)
            ->assertOk()->assertJsonPath('result.serverInfo.name', 'GitLab Tools');

        $tools = $this->rpc('tools/list', token: $token)->assertOk()->json('result.tools');
        $this->assertSame(['list_milestones', 'list_milestone_issues', 'get_burndown', 'get_issue'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
        }

        $replacement = $this->post(route('settings.mcp.store'), ['current_password' => 'password'])
            ->assertOk()->viewData('token');
        $this->rpc('tools/list', token: $token)->assertUnauthorized();
        $this->rpc('tools/list', token: $replacement)->assertOk();

        $this->delete(route('settings.mcp.destroy'))->assertRedirect(route('settings.mcp.show'));
        $this->rpc('tools/list', token: $replacement)->assertUnauthorized();
    }

    public function test_tools_use_the_configured_project_and_share_the_web_burndown_cache(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 11, 25)->setTime(12, 0));
        config([
            'services.gitlab.url' => 'https://gitlab.example.com',
            'services.gitlab.project' => '123',
            'services.gitlab.token' => 'testing',
            'services.gitlab.workdays' => [1, 2, 3, 4, 5],
            'services.gitlab.ignored_issue_labels' => ['Excluded'],
        ]);

        $projectUrl = 'https://gitlab.example.com/api/v4/projects/123';
        $milestone = ['id' => 10, 'title' => 'Sprint 2', 'start_date' => '2026-11-23', 'due_date' => '2026-11-27'];
        $issue = [
            'iid' => 7,
            'title' => 'Story',
            'state' => 'opened',
            'labels' => ['SP-5', 'Review'],
            'created_at' => '2026-11-23',
            'web_url' => 'https://gitlab.example.com/issues/7',
        ];
        Http::preventStrayRequests();
        Http::fake([
            "$projectUrl/milestones?*" => Http::response([$milestone]),
            "$projectUrl/milestones/10" => Http::response($milestone),
            "$projectUrl/milestones/10/issues?*" => Http::response([$issue, ['iid' => 8, 'labels' => ['excluded']]]),
            "$projectUrl/issues/7/resource_label_events?*" => Http::response([]),
            "$projectUrl/issues/7" => Http::response($issue + ['description' => 'Acceptance criteria']),
            "$projectUrl/issues/8" => Http::response(['confidential' => true, 'description' => 'Private']),
        ]);

        $token = str_repeat('a', 64);
        $user = User::factory()->create([
            'mcp_token_hash' => hash('sha256', $token),
            'burndown_line_labels' => ['Review'],
        ]);
        $webChart = $this->actingAs($user)->get(route('burndown.show', ['milestone' => 10, 'metric' => 'story_points']))
            ->assertOk()->viewData('chart');

        $this->assertSame([$milestone], $this->tool($token, 'list_milestones', ['project' => '999'])['milestones']);
        $issues = $this->tool($token, 'list_milestone_issues', ['milestone_id' => 10])['issues'];
        $this->assertSame([7], array_column($issues, 'iid'));
        $this->assertEquals(5, $issues[0]['story_points']);
        $this->assertEquals($webChart, $this->tool($token, 'get_burndown', ['milestone_id' => 10, 'metric' => 'story_points'])['chart']);
        $this->assertSame('Acceptance criteria', $this->tool($token, 'get_issue', ['issue_number' => 7])['issue']['description']);

        $this->rpc('tools/call', ['name' => 'get_issue', 'arguments' => ['issue_number' => 8]], $token)
            ->assertOk()->assertJsonPath('result.isError', true)->assertDontSee('Private');
        $this->rpc('tools/call', ['name' => 'list_milestone_issues', 'arguments' => ['milestone_id' => -1]], $token)
            ->assertOk()->assertJsonPath('result.isError', true);

        Http::assertSentCount(7);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
            $this->assertStringStartsWith("$projectUrl/", $request->url());
        }
    }

    private function tool(string $token, string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments], $token)
            ->assertOk()->assertJsonPath('result.isError', false);

        return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function rpc(string $method, array $params = [], ?string $token = null): TestResponse
    {
        $headers = ['Accept' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson(route('api.mcp'), [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => (object) $params,
        ], $headers);
    }
}
