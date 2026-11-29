<?php

namespace App\Http\Resources;

use App\Models\PlanningTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PlanningTask */
class DiscordPlanningTaskResource extends JsonResource
{
    /** @return array{id: string, title: string, completed: bool} */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'title' => $this->title,
            'completed' => $this->completed_at !== null,
        ];
    }
}
