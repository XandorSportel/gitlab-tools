<?php

namespace App\Services;

use App\Models\PlanningIssue;
use App\Models\PlanningTask;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class PlanningTaskCreation
{
    /** @param array{title: string, description?: ?string, gitlab_url?: ?string, assignee_ids?: list<int|string>} $data */
    public function create(User $creator, array $data, ?PlanningIssue $issue): PlanningTask
    {
        return DB::transaction(function () use ($creator, $data, $issue): PlanningTask {
            $task = new PlanningTask(Arr::only($data, ['title', 'description', 'gitlab_url']));
            $task->issue()->associate($issue);
            $task->creator()->associate($creator);
            $task->save();
            $task->assignees()->attach($data['assignee_ids'] ?? []);

            return $task;
        });
    }
}
