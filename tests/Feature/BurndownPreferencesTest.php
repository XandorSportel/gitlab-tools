<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BurndownPreferencesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_chart_preference_hides_only_the_explanation(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 11, 25)->setTime(12, 0));
        config([
            'services.gitlab.url' => 'https://gitlab.example.com',
            'services.gitlab.project' => '123',
            'services.gitlab.token' => 'testing',
            'services.gitlab.workdays' => [1, 2, 3, 4, 5],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://gitlab.example.com/api/v4/projects/123/milestones/10' => Http::response([
                'title' => 'Sprint fixture', 'start_date' => '2026-11-23', 'due_date' => '2026-11-27',
            ]),
            'https://gitlab.example.com/api/v4/projects/123/milestones/10/issues?*' => Http::response([
                ['iid' => 7, 'title' => 'Story', 'state' => 'opened', 'labels' => ['SP-5'], 'created_at' => '2026-11-23', 'web_url' => 'https://gitlab.example.com/issues/7'],
            ]),
            'https://gitlab.example.com/api/v4/projects/123/issues/7/resource_label_events?*' => Http::response([
                ['created_at' => '2026-11-23', 'action' => 'add', 'label' => ['name' => 'SP-5']],
                ['created_at' => '2026-11-24', 'action' => 'add', 'label' => ['name' => 'Review']],
                ['created_at' => '2026-11-25', 'action' => 'remove', 'label' => ['name' => 'Review']],
            ]),
        ]);

        $user = User::factory()->create();
        $chart = route('burndown.show', ['milestone' => 10, 'metric' => 'story_points']);
        $settings = route('settings');

        $this->actingAs($user)->get($chart)
            ->assertOk()
            ->assertSeeHtml('<span>Ideal remaining today</span><strong>2</strong>');

        $this->from($settings)->patch(route('settings.burndown.update'), [
            'workdays' => [1, 2, 3, 4, 5], 'completed_labels' => 'Done', 'line_labels' => 'Review, , review, Done', 'hide_chart_text' => '1',
            'open_issue_labels' => 'Doing, , doing, Ready',
            'soft_deadline' => '2026-11-26',
        ])->assertRedirect($settings);

        $this->assertTrue($user->fresh()->burndown_hide_chart_text);
        $this->assertSame(['Doing', 'Ready'], $user->fresh()->burndown_open_issue_labels);
        $this->assertSame('2026-11-26', $user->fresh()->burndown_soft_deadline->toDateString());
        $this->get($chart)
            ->assertOk()
            ->assertViewHas('softDeadlineDay', 3)
            ->assertViewHas('chart', fn (array $chart): bool => $chart['actual'] === [5.0, 5.0, 5.0, null, null]
                && $chart['labelLines'] === [
                    ['label' => 'Review', 'values' => [5.0, 0, 5.0, null, null]],
                    ['label' => 'Done', 'values' => [5.0, 5.0, 5.0, null, null]],
                ])
            ->assertSeeText('Review remaining: 0')
            ->assertDontSeeText('Daily remaining work compared with the ideal trajectory.')
            ->assertDontSeeText('Working days')
            ->assertDontSeeText('Completion labels')
            ->assertSeeHtml('<span>Ideal remaining today</span><strong>2</strong>')
            ->assertSeeInOrder(['All milestones', 'Measure by', 'Initial scope', 'Burndown trajectory', 'id="burndown"', 'Daily changes'], false);

        $this->from($settings)->patch(route('settings.burndown.update'), [
            'workdays' => [1, 2, 3, 4, 5],
            'completed_labels' => 'Done',
            'days_off' => ['2026-11-25', '2026-11-24', '2026-11-25', ''],
        ])->assertRedirect($settings);

        $this->assertSame(['2026-11-24', '2026-11-25'], $user->fresh()->burndown_days_off);
        $this->get($settings)
            ->assertOk()
            ->assertSeeHtml('value="Doing, Ready"')
            ->assertSeeHtml('value="2026-11-26"')
            ->assertSeeHtml('value="2026-11-24"')
            ->assertSeeHtml('value="2026-11-25"');
        $this->get($chart)->assertViewHas('chart', fn (array $chart): bool => $chart['workingDays'] === [true, false, false, true, true]
            && $chart['ideal'] === [5.0, 5.0, 5.0, 2.5, 0.0]
            && $chart['actual'] === [5.0, 5.0, 5.0, null, null]);

        $this->from($settings)->patch(route('settings.burndown.update'), [
            'workdays' => [1, 2, 3, 4, 5],
            'completed_labels' => 'Done',
            'days_off' => ['2026-02-30'],
            'soft_deadline' => '2026-02-30',
        ])->assertSessionHasErrors(['days_off.0', 'soft_deadline']);

        $this->from($settings)->patch(route('settings.burndown.update'), [
            'workdays' => [1, 2, 3, 4, 5],
            'completed_labels' => 'Done',
            'soft_deadline' => '2026-11-28',
        ])->assertRedirect($settings);
        $this->get($chart)->assertViewHas('softDeadlineDay', fn (?int $day): bool => $day === null);

        $this->delete(route('settings.burndown.reset'))->assertRedirect($settings);
        $this->assertNull($user->fresh()->burndown_soft_deadline);
        $this->assertNull($user->fresh()->burndown_days_off);
        $this->assertNull($user->fresh()->burndown_line_labels);
        $this->assertNull($user->fresh()->burndown_open_issue_labels);
        $this->assertFalse($user->fresh()->burndown_hide_chart_text);
        $this->get($chart)->assertSeeText('Daily remaining work compared with the ideal trajectory.');
    }
}
