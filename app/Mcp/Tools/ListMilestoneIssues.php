<?php

namespace App\Mcp\Tools;

use App\Services\BurndownCalculator;
use App\Services\GitLabProject;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_milestone_issues')]
#[Description('List the issues included in the burndown for a milestone. Use list_milestones to find its ID.')]
#[IsReadOnly]
class ListMilestoneIssues extends Tool
{
    public function handle(Request $request, GitLabProject $gitLab, BurndownCalculator $calculator): Response
    {
        $arguments = $request->validate(['milestone_id' => ['required', 'integer', 'min:1']]);
        $issues = $gitLab->milestoneIssues((int) $arguments['milestone_id']);

        return Response::json(['issues' => array_map(
            fn (array $issue): array => Arr::only($issue, ['iid', 'title', 'state', 'labels', 'weight', 'web_url']) + [
                'story_points' => $calculator->storyPoints($issue['labels'] ?? []),
            ],
            $issues,
        )]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'milestone_id' => $schema->integer()->min(1)->required(),
        ];
    }
}
