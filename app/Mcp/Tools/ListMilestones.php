<?php

namespace App\Mcp\Tools;

use App\Services\GitLabProject;
use Illuminate\Support\Arr;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_milestones')]
#[Description('List the milestones in the configured project, including IDs and dates.')]
#[IsReadOnly]
class ListMilestones extends Tool
{
    public function handle(GitLabProject $gitLab): Response
    {
        $milestones = $gitLab->client()->milestones($gitLab->project());

        return Response::json(['milestones' => array_map(
            fn (array $milestone): array => Arr::only($milestone, ['id', 'title', 'state', 'start_date', 'due_date', 'web_url']),
            $milestones,
        )]);
    }
}
