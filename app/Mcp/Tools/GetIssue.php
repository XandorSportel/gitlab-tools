<?php

namespace App\Mcp\Tools;

use App\Services\GitLabProject;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_issue')]
#[Description('Look up a non-confidential issue in the configured project by its GitLab issue number.')]
#[IsReadOnly]
class GetIssue extends Tool
{
    public function handle(Request $request, GitLabProject $gitLab): Response
    {
        $arguments = $request->validate(['issue_number' => ['required', 'integer', 'min:1']]);
        $issue = $gitLab->client()->issue($gitLab->project(), (int) $arguments['issue_number']);

        if ($issue === null || ($issue['confidential'] ?? false)) {
            return Response::error('Issue not found.');
        }

        return Response::json(['issue' => Arr::only(
            $issue,
            ['iid', 'title', 'description', 'state', 'labels', 'weight', 'web_url'],
        )]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'issue_number' => $schema->integer()->min(1)->required(),
        ];
    }
}
