<?php

namespace App\Http\Controllers;

use App\Services\BurndownCalculator;
use App\Services\GitLabProject;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

class BurndownController extends Controller
{
    public function index(GitLabProject $gitLab): View
    {
        $milestones = [];

        try {
            $milestones = $gitLab->client()->milestones($gitLab->project());
        } catch (Throwable $e) {
            return view('burndown', compact('milestones'))->with('error', $e->getMessage());
        }

        return view('burndown', compact('milestones'));
    }

    public function show(Request $request, int $milestone, BurndownCalculator $calculator, GitLabProject $gitLab): View|RedirectResponse
    {
        $requestedMetric = $request->string('metric')->toString();
        $metric = in_array($requestedMetric, ['count', 'weight', 'story_points'], true)
            ? $requestedMetric
            : 'count';

        try {
            $client = $gitLab->client();
            $milestoneData = $client->milestone($gitLab->project(), $milestone);
            $issues = $gitLab->issuesWithHistory($milestone);
            $burndownSettings = $request->user()->burndownSettings();
            $chart = $calculator->calculate(
                $milestoneData,
                $issues,
                $metric,
                $burndownSettings['completedLabels'],
                $burndownSettings['workdays'],
                $burndownSettings['lineLabels'],
                $burndownSettings['daysOff'],
            );
            $completedByAssignee = $calculator->completedByAssignee($issues, $burndownSettings['completedLabels']);
        } catch (Throwable $e) {
            return redirect()->route('burndown.index')->withErrors(['chart' => $e->getMessage()]);
        }

        $healthCheck = $calculator->healthCheck($issues, $burndownSettings['completedLabels']);
        $openIssuesByAssignee = $calculator->openIssuesByAssignee($issues, $burndownSettings['openIssueLabels'], $burndownSettings['completedLabels']);
        $softDeadline = $burndownSettings['softDeadline'];
        $softDeadlineDay = $softDeadline !== null && $softDeadline >= $milestoneData['start_date'] && $softDeadline <= $milestoneData['due_date']
            ? (int) CarbonImmutable::parse($milestoneData['start_date'])->diffInDays(CarbonImmutable::parse($softDeadline))
            : null;

        return view('chart', compact('milestoneData', 'issues', 'chart', 'metric', 'burndownSettings', 'healthCheck', 'completedByAssignee', 'openIssuesByAssignee', 'softDeadlineDay'));
    }

    public function retrospective(Request $request, BurndownCalculator $calculator, GitLabProject $gitLab): View
    {
        $validated = $request->validate([
            'all' => ['sometimes', 'boolean'],
            'milestones' => ['sometimes', 'array'],
            'milestones.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $selected = array_map(intval(...), $validated['milestones'] ?? []);
        $milestones = $rows = [];
        $error = null;
        $settings = $request->user()->burndownSettings();

        try {
            $client = $gitLab->client();
            $today = CarbonImmutable::today()->toDateString();
            $milestones = array_filter($client->milestones($gitLab->project()), fn (array $milestone): bool => isset($milestone['start_date'], $milestone['due_date'])
                && $milestone['start_date'] <= $milestone['due_date']
                && $milestone['due_date'] < $today
            );
            if ($validated['all'] ?? false) {
                $selected = array_map(intval(...), array_column($milestones, 'id'));
            }

            foreach ($milestones as $milestone) {
                if (! in_array((int) $milestone['id'], $selected, true)) {
                    continue;
                }

                try {
                    $issues = $gitLab->issuesWithHistory((int) $milestone['id']);
                    $rows[] = [
                        'milestone' => $milestone,
                        'points' => $calculator->retrospective($milestone, $issues, $settings['completedLabels']),
                        'completedByAssignee' => $calculator->completedByAssignee(
                            $issues,
                            $settings['completedLabels'],
                            CarbonImmutable::parse($milestone['due_date'])->startOfDay(),
                        ),
                    ];
                } catch (Throwable $exception) {
                    report($exception);
                    $rows[] = ['milestone' => $milestone, 'points' => null];
                }
            }
        } catch (Throwable $exception) {
            report($exception);
            $error = 'Unable to load milestones from GitLab.';
        }

        return view('retrospective', compact('milestones', 'rows', 'selected', 'settings', 'error'));
    }
}
