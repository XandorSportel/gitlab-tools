<?php

namespace App\Services;

use App\Models\PlanningTask;
use Illuminate\Support\Facades\DB;

class PlanningTaskCompletion
{
    public function update(PlanningTask $task, bool $completed): void
    {
        DB::transaction(function () use ($task, $completed): void {
            $taskQuery = PlanningTask::query()->whereKey($task->getKey());
            $changed = $completed
                ? $taskQuery->whereNull('completed_at')->update(['completed_at' => now()])
                : $taskQuery->whereNotNull('completed_at')->update(['completed_at' => null]);

            if ($changed) {
                $task->issue()->touch();
            }
        });
    }
}
