<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GitLabClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token,
    ) {}

    public function project(string $project): array
    {
        return $this->get('/projects/'.rawurlencode($project));
    }

    public function milestones(string $project): array
    {
        $milestones = $this->all('/projects/'.rawurlencode($project).'/milestones');

        usort($milestones, fn (array $a, array $b) => strcmp(
            $b['due_date'] ?? '0000-00-00',
            $a['due_date'] ?? '0000-00-00',
        ));

        return $milestones;
    }

    public function milestone(string $project, int $milestoneId): array
    {
        return $this->get('/projects/'.rawurlencode($project).'/milestones/'.$milestoneId);
    }

    public function milestoneIssues(string $project, int $milestoneId, bool $cached = false): array
    {
        $path = '/projects/'.rawurlencode($project).'/milestones/'.$milestoneId.'/issues';

        if (! $cached) {
            return $this->all($path);
        }

        $key = 'gitlab:milestone-issues:'.hash('sha256', implode("\n", [$this->baseUrl, $this->token, $path]));

        return Cache::remember($key, 60, fn (): array => $this->all($path));
    }

    /** @return array{list<array>, bool} */
    public function issuePage(string $project, int $page): array
    {
        $response = $this->request()->get('/projects/'.rawurlencode($project).'/issues', [
            'scope' => 'all',
            'order_by' => 'created_at',
            'sort' => 'desc',
            'per_page' => 10,
            'page' => $page,
        ])->throw();

        return [$response->json(), (int) $response->header('X-Next-Page') > $page
            || preg_match('/rel="next"/', $response->header('Link')) === 1];
    }

    public function issue(string $project, int $number): ?array
    {
        $response = $this->request()->retry(2, 200, throw: false)->get('/projects/'.rawurlencode($project).'/issues/'.$number);

        return $response->notFound() ? null : $response->throw()->json();
    }

    /** @param list<int> $numbers */
    public function issuesByNumber(string $project, array $numbers): array
    {
        $issueParameters = array_map(fn (int $number): string => 'iids%5B%5D='.$number, $numbers);
        $query = 'scope=all&confidential=false&per_page=50&'.implode('&', $issueParameters);

        return $this->get('/projects/'.rawurlencode($project).'/issues', $query);
    }

    public function issueLabelEvents(string $project, int $issueIid, ?string $updatedAt = null): array
    {
        $path = '/projects/'.rawurlencode($project).'/issues/'.$issueIid.'/resource_label_events';
        $key = 'gitlab:label-events:'.hash('sha256', implode("\n", [$this->baseUrl, $this->token, $path, $updatedAt]));

        $cacheSeconds = filled($updatedAt) ? 900 : 120;

        return Cache::remember($key, $cacheSeconds, function () use ($path): array {
            $events = $this->all($path);

            usort($events, fn (array $first, array $second) => strcmp(
                $first['created_at'],
                $second['created_at'],
            ));

            return array_map(fn (array $event): array => [
                'created_at' => $event['created_at'],
                'action' => $event['action'],
                'label' => $event['label'] === null ? null : ['name' => $event['label']['name']],
            ], $events);
        });
    }

    private function get(string $path, array|string $query = []): array
    {
        $response = $this->request()->get($path, $query);

        if ($response->failed()) {
            $message = $response->json('message') ?: 'GitLab returned HTTP '.$response->status().'.';
            throw new RuntimeException(is_array($message) ? json_encode($message) : $message);
        }

        return $response->json();
    }

    private function all(string $path, array $query = []): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $this->request()->get($path, $query + ['per_page' => 100, 'page' => $page]);
            if ($response->failed()) {
                throw new RuntimeException($response->json('message') ?: 'GitLab returned HTTP '.$response->status().'.');
            }
            $items = array_merge($items, $response->json());
            $next = $response->header('X-Next-Page');
            $page = $next !== '' ? (int) $next : 0;
        } while ($page > 0);

        return $items;
    }

    private function request(): PendingRequest
    {
        $request = Http::baseUrl(rtrim($this->baseUrl, '/').'/api/v4')
            ->withHeaders(['PRIVATE-TOKEN' => $this->token])
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->retry(2, 200);

        $caBundle = config('services.gitlab.ca_bundle');
        if (filled($caBundle)) {
            $request->withOptions(['verify' => $caBundle]);
        }

        return $request;
    }
}
