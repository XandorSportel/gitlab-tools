<?php

namespace App\Services;

use RuntimeException;

class GitLabProject
{
    public function milestoneIssues(int $milestone): array
    {
        return array_values(array_filter(
            $this->client()->milestoneIssues($this->project(), $milestone, cached: true),
            fn (array $issue): bool => ! $this->hasConfiguredLabel($issue, config('services.gitlab.ignored_issue_labels')),
        ));
    }

    public function issuesWithHistory(int $milestone): array
    {
        $client = $this->client();
        $project = $this->project();

        return array_map(function (array $issue) use ($client, $project): array {
            $issue['label_events'] = $client->issueLabelEvents($project, $issue['iid'], $issue['updated_at'] ?? null);

            return $issue;
        }, $this->milestoneIssues($milestone));
    }

    public function client(): GitLabClient
    {
        $url = config('services.gitlab.url');
        $token = config('services.gitlab.token');
        if (! $token) {
            throw new RuntimeException('GITLAB_TOKEN is not configured in the environment.');
        }

        return new GitLabClient($url, $token);
    }

    public function project(): string
    {
        $project = config('services.gitlab.project');
        if (! $project) {
            throw new RuntimeException('GITLAB_PROJECT is not configured in the environment.');
        }

        return $project;
    }

    /**
     * @param  array<int, string>  $configuredLabels
     */
    private function hasConfiguredLabel(array $issue, array $configuredLabels): bool
    {
        $issueLabels = array_map(mb_strtolower(...), $issue['labels'] ?? []);

        foreach ($configuredLabels as $configuredLabel) {
            if (in_array(mb_strtolower($configuredLabel), $issueLabels, true)) {
                return true;
            }
        }

        return false;
    }
}
