<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'mcp_token_hash'])]
class User extends Authenticatable
{
    public const array WEEKDAY_NAMES = [
        1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday',
        5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday',
    ];

    /** @return array{workdays: list<int>, daysOff: list<string>, softDeadline: ?string, completedLabels: list<string>, lineLabels: list<string>, openIssueLabels: list<string>, personalWorkdays: bool, personalLabels: bool, hideChartText: bool} */
    public function burndownSettings(): array
    {
        return [
            'workdays' => $this->burndown_workdays ?? config('services.gitlab.workdays'),
            'daysOff' => $this->burndown_days_off ?? [],
            'softDeadline' => $this->burndown_soft_deadline?->toDateString(),
            'completedLabels' => $this->burndown_completed_labels ?? config('services.gitlab.completed_labels'),
            'lineLabels' => $this->burndown_line_labels ?? [],
            'openIssueLabels' => $this->burndown_open_issue_labels ?? [],
            'personalWorkdays' => $this->burndown_workdays !== null,
            'personalLabels' => $this->burndown_completed_labels !== null,
            'hideChartText' => $this->burndown_hide_chart_text ?? false,
        ];
    }

    public function planningDoneLabel(): string
    {
        return $this->planning_done_label ?? 'Done';
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'burndown_workdays' => 'array',
            'burndown_days_off' => 'array',
            'burndown_soft_deadline' => 'immutable_date',
            'burndown_completed_labels' => 'array',
            'burndown_line_labels' => 'array',
            'burndown_open_issue_labels' => 'array',
            'burndown_hide_chart_text' => 'boolean',
            'planning_milestone_id' => 'integer',
        ];
    }
}
