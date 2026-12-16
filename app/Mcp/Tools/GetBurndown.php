<?php

namespace App\Mcp\Tools;

use App\Services\BurndownCalculator;
use App\Services\GitLabProject;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_burndown')]
#[Description('Get the milestone burndown, including ideal and actual values, label lines and daily issue changes.')]
#[IsReadOnly]
class GetBurndown extends Tool
{
    public function handle(Request $request, HttpRequest $httpRequest, GitLabProject $gitLab, BurndownCalculator $calculator): Response
    {
        $arguments = $request->validate([
            'milestone_id' => ['required', 'integer', 'min:1'],
            'metric' => ['sometimes', Rule::in(['count', 'weight', 'story_points'])],
        ]);

        $milestoneId = (int) $arguments['milestone_id'];
        $milestone = $gitLab->client()->milestone($gitLab->project(), $milestoneId);
        $settings = $httpRequest->user()->burndownSettings();

        return Response::json([
            'milestone' => Arr::only($milestone, ['id', 'title', 'start_date', 'due_date', 'web_url']),
            'chart' => $calculator->calculate(
                $milestone,
                $gitLab->issuesWithHistory($milestoneId),
                $arguments['metric'] ?? 'count',
                $settings['completedLabels'],
                $settings['workdays'],
                $settings['lineLabels'],
                $settings['daysOff'],
            ),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'milestone_id' => $schema->integer()->min(1)->required(),
            'metric' => $schema->string()->enum(['count', 'weight', 'story_points'])->default('count'),
        ];
    }
}
