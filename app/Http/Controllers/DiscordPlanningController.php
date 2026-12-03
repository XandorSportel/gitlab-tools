<?php

namespace App\Http\Controllers;

use App\Http\Resources\DiscordPlanningTaskResource;
use App\Models\PlanningIssue;
use App\Services\GitLabClient;
use App\Services\PlanningSprint;
use App\Services\PlanningTaskCompletion;
use App\Services\PlanningTaskCreation;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DiscordPlanningController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        $page = (int) ($validated['page'] ?? 1);

        [$issues, $hasNext] = $this->readGitLab(fn (GitLabClient $client, string $project): array => $client->issuePage($project, $page));

        return response()->json([
            'issues' => array_map($this->issueSummary(...), $issues),
            'page' => $page,
            'hasNext' => $hasNext,
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        // Bare query segments such as "&113" arrive as parameter names after PHP parses them.
        preg_match('/(?:^|&)ids=([^&]*(?:&[^&=]+(?=&|$))*)/', $request->server('QUERY_STRING', ''), $matches);
        $request->merge(['ids' => isset($matches[1]) ? array_map(urldecode(...), explode('&', $matches[1])) : []]);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'list', 'min:1', 'max:50'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $numbers = array_map(intval(...), $validated['ids']);
        $issues = $this->readGitLab(fn (GitLabClient $client, string $project): array => $client->issuesByNumber($project, $numbers));
        $issuesByNumber = array_column($issues, null, 'iid');
        $found = [];
        $missing = [];

        foreach ($numbers as $number) {
            $issue = $issuesByNumber[$number] ?? null;
            if ($issue === null || ($issue['confidential'] ?? false)) {
                $missing[] = $number;

                continue;
            }

            $found[] = $this->issueSummary($issue) + [
                'url' => $issue['web_url'],
                'description' => $this->userStoryDescription($issue['description'] ?? ''),
            ];
        }

        return response()->json(['issues' => $found, 'missing' => $missing]);
    }

    public function show(Request $request, string $number, PlanningSprint $sprint): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000000']]);
        $issue = $this->findIssue($number);
        $localIssue = $this->localIssue($sprint, $issue);
        $tasks = $localIssue?->tasks();
        $total = $tasks ? (clone $tasks)->count() : 0;
        $completed = $tasks?->whereNotNull('completed_at')->count() ?? 0;
        $lastPage = max(1, (int) ceil($total / 10));
        $page = min((int) ($validated['page'] ?? 1), $lastPage);

        return response()->json([
            'issue' => $this->issueSummary($issue),
            'tasks' => $localIssue ? DiscordPlanningTaskResource::collection(
                $localIssue->tasks()->orderBy('id')->forPage($page, 10)->get(),
            ) : [],
            'total' => $total,
            'completed' => $completed,
            'page' => $page,
            'hasNext' => $page < $lastPage,
            'canComplete' => $request->user()->can('edit planning tasks'),
            'canCreate' => $request->user()->can('create planning tasks'),
            'canDelete' => $request->user()->can('delete planning tasks'),
        ]);
    }

    public function complete(Request $request, string $number, PlanningSprint $sprint, PlanningTaskCompletion $completion): JsonResponse
    {
        abort_unless($request->user()->can('edit planning tasks'), 403);

        $validated = $request->validate([
            'tasks' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'tasks.*' => ['required', 'integer', 'min:1', 'distinct'],
            'completed' => ['sometimes', 'required', 'boolean'],
        ]);
        $issue = $this->localIssue($sprint, $this->findIssue($number));
        abort_if($issue === null, 404);

        $completed = $request->boolean('completed', true);

        DB::transaction(function () use ($issue, $validated, $completion, $completed): void {
            $tasks = $issue->tasks()->whereKey($validated['tasks'])->orderBy('id')->lockForUpdate()->get();
            abort_unless($tasks->count() === count($validated['tasks']), 404);

            foreach ($tasks as $task) {
                $completion->update($task, $completed);
            }
        });

        return response()->json(['completed' => $completed]);
    }

    public function store(Request $request, string $number, PlanningSprint $sprint, PlanningTaskCreation $creation): JsonResponse
    {
        abort_unless($request->user()->can('create planning tasks'), 403);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);
        $issue = $this->findIssue($number);

        $task = DB::transaction(fn () => $creation->create(
            $request->user(),
            $validated,
            $sprint->localIssue((int) $issue['id']),
        ));

        return DiscordPlanningTaskResource::make($task)->response()->setStatusCode(201);
    }

    public function destroy(Request $request, string $number, string $task, PlanningSprint $sprint): JsonResponse
    {
        abort_unless($request->user()->can('delete planning tasks'), 403);

        $taskId = filter_var($task, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($taskId === false, 404);

        $issue = $this->localIssue($sprint, $this->findIssue($number));
        abort_if($issue === null, 404);

        DB::transaction(function () use ($issue, $taskId): void {
            $issue->tasks()->whereKey($taskId)->lockForUpdate()->firstOrFail()->delete();
        });

        return response()->json(['deleted' => true]);
    }

    private function findIssue(string $number): array
    {
        abort_unless(filter_var($number, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);

        $issue = $this->readGitLab(fn (GitLabClient $client, string $project): ?array => $client->issue($project, (int) $number));
        abort_if($issue === null, 404);

        return $issue;
    }

    private function localIssue(PlanningSprint $sprint, array $issue): ?PlanningIssue
    {
        return PlanningIssue::query()
            ->where('gitlab_instance', $sprint->instance())
            ->where('gitlab_issue_id', $issue['id'])
            ->first();
    }

    /** @return array{number: int, title: string} */
    private function issueSummary(array $issue): array
    {
        return ['number' => (int) $issue['iid'], 'title' => $issue['title']];
    }

    private function userStoryDescription(string $description): ?string
    {
        preg_match('/^ {0,3}#{1,6}\h+User\h+Story(?:\h+#+)?\h*\R(.*?)(?=^ {0,3}#{1,6}\h|\z)/ims', $description, $matches);
        $story = trim($matches[1] ?? '');

        return $story === '' ? null : $story;
    }

    private function readGitLab(callable $read): mixed
    {
        $project = config('services.gitlab.project');
        $token = config('services.gitlab.token');
        abort_if(blank($project) || blank($token), 503);

        try {
            return $read(new GitLabClient((string) config('services.gitlab.url'), $token), (string) $project);
        } catch (HttpClientException|RuntimeException $exception) {
            report($exception);
            abort(503);
        }
    }
}
