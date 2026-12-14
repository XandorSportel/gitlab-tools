<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\GetBurndown;
use App\Mcp\Tools\GetIssue;
use App\Mcp\Tools\ListMilestoneIssues;
use App\Mcp\Tools\ListMilestones;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('GitLab Tools')]
#[Instructions('Read sprint data from the configured GitLab project. Use list_milestones to find a milestone ID. Issue numbers are the project-relative numbers displayed after # in GitLab.')]
class GitLabToolsServer extends Server
{
    protected array $tools = [
        ListMilestones::class,
        ListMilestoneIssues::class,
        GetBurndown::class,
        GetIssue::class,
    ];
}
