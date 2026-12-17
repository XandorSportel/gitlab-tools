@extends('layouts.app')
@section('title','Settings — GitLab Tools')
@section('header','Settings')
@section('content')
<div class="page-head"><div><h2>Application settings</h2><p>Runtime configuration for this GitLab Tools installation.</p></div></div>
<section class="card" style="max-width:760px;margin-bottom:18px">
    <h3 class="section-title">AI connection</h3>
    <p class="section-copy">Connect Codex or Claude Code to read issues, milestones and burndown data.</p>
    <a class="button secondary" href="{{ route('settings.mcp.show') }}">Manage MCP connection</a>
</section>
<section class="card" style="max-width:760px"><h3 class="section-title">GitLab connection</h3><p class="section-copy">These values are managed through the server environment and cannot be changed here.</p><div class="settings-list"><div class="setting-row"><strong>GitLab URL</strong><span>{{ $gitlab['url'] }}</span></div><div class="setting-row"><strong>Project</strong><span>{{ $gitlab['project'] ?: 'Not configured' }}</span></div><div class="setting-row"><strong>Access token</strong><span class="{{ $gitlab['token_configured'] ? 'ok':'bad' }}">{{ $gitlab['token_configured'] ? 'Configured':'Not configured' }}</span></div></div></section>
<section class="card" style="max-width:760px;margin-top:18px">
    <h3 class="section-title">Burndown preferences</h3>
    <section aria-labelledby="project-defaults-heading" style="background:var(--bg);border:1px solid var(--line);border-radius:8px;padding:16px;margin-bottom:24px">
        <h4 id="project-defaults-heading" class="section-title">Project defaults</h4>
        <p class="section-copy">Managed on the server and used when you have no personal preferences.</p>
        <dl>
            <div class="setting-row" style="grid-template-columns:repeat(auto-fit,minmax(min(100%, 170px),1fr));gap:6px">
                <dt class="muted">Working days</dt>
                <dd>{{ count($projectWorkdays) === 7 ? 'Every day' : implode(', ', array_intersect_key(\App\Models\User::WEEKDAY_NAMES, array_flip($projectWorkdays))) }}</dd>
            </div>
            <div class="setting-row" style="grid-template-columns:repeat(auto-fit,minmax(min(100%, 170px),1fr));gap:6px">
                <dt class="muted">Completion labels</dt>
                <dd style="display:flex;flex-wrap:wrap;gap:6px">
                    @forelse($projectCompletedLabels as $label)
                        <span class="badge" style="overflow-wrap:anywhere">{{ $label }}</span>
                    @empty
                        <span>Closed issues only</span>
                    @endforelse
                </dd>
            </div>
        </dl>
    </section>
    @if(session('status'))<div class="alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="alert" role="alert">{{ $errors->first() }}</div>@endif
    <h4 class="section-title" style="margin-bottom:12px">Personal preferences</h4>
    <form method="post" action="{{ route('settings.burndown.update') }}">
        @csrf
        @method('PATCH')
        <fieldset>
            <legend>Working days</legend>
            <p class="section-copy">The ideal line drops on working days. Actual progress is shown every day.</p>
            @foreach(\App\Models\User::WEEKDAY_NAMES as $number => $day)
                <label style="display:inline-block;margin-right:12px">
                    <input style="width:auto" type="checkbox" name="workdays[]" value="{{ $number }}"
                        @checked(in_array($number, (array) old('workdays', $errors->any() ? [] : $workdays)))>
                    {{ $day }}
                </label>
            @endforeach
        </fieldset>
        <fieldset id="burndown-days-off" style="margin-top:16px">
            <legend>Days off</legend>
            <p id="days-off-help" class="section-copy">Choose individual dates to exclude from the ideal burndown.</p>
            <div data-date-rows>
                @foreach(array_filter((array) old('days_off', $daysOff), 'is_string') ?: [''] as $date)
                    <div class="mb-2 flex flex-wrap items-center gap-2" data-date-row>
                        <input class="w-auto!" type="date" name="days_off[]" value="{{ $date }}" aria-label="Day off" aria-describedby="days-off-help">
                        <button class="button secondary" type="button" data-remove-date>Remove</button>
                    </div>
                @endforeach
            </div>
            <button class="button secondary" type="button" data-add-date>Add date</button>
        </fieldset>
        <div style="margin:16px 0">
            <label for="soft_deadline">Soft deadline</label>
            <input id="soft_deadline" name="soft_deadline" type="date" style="width:auto"
                   value="{{ old('soft_deadline', $softDeadline) }}" aria-describedby="soft-deadline-help">
            <p id="soft-deadline-help" class="section-copy">Show a vertical line when this date falls within the milestone. Leave blank to hide it.</p>
        </div>
        <div style="margin:16px 0">
            <label for="completed_labels">Completion labels</label>
            <input id="completed_labels" name="completed_labels" maxlength="1000" value="{{ old('completed_labels', implode(', ', $completedLabels)) }}" aria-describedby="completed-labels-help">
            <p id="completed-labels-help" class="section-copy">Separate GitLab labels with commas. Leave blank to count only closed issues as complete.</p>
        </div>
        <div style="margin:16px 0">
            <label for="line_labels">Burndown lines per label</label>
            <input id="line_labels" name="line_labels" maxlength="1000" value="{{ old('line_labels', implode(', ', $lineLabels)) }}" aria-describedby="line-labels-help">
            <p id="line-labels-help" class="section-copy">Enter comma-separated labels for extra lines. Each line shows remaining work that has yet to reach that label. Closed issues and issues with a completion label are excluded. Leave blank to hide extra lines.</p>
        </div>
        <div style="margin:16px 0">
            <label for="open_issue_labels">Open issues by assignee labels</label>
            <input id="open_issue_labels" name="open_issue_labels" maxlength="1000" value="{{ old('open_issue_labels', implode(', ', $openIssueLabels)) }}" aria-describedby="open-issue-labels-help">
            <p id="open-issue-labels-help" class="section-copy">Enter comma-separated GitLab labels to show matching open issues by assignee on the burndown page.</p>
        </div>
        <input type="hidden" name="hide_chart_text" value="0">
        <label class="mb-4">
            <input class="w-auto!" type="checkbox" name="hide_chart_text" value="1" @checked(old('hide_chart_text', $hideChartText))>
            Hide the burndown chart explanation
        </label>
        <button type="submit" class="primary">Save burndown preferences</button>
    </form>
    @if($personalWorkdays || $personalLabels || $lineLabels || $openIssueLabels || $hideChartText || $daysOff || $softDeadline)
        <form method="post" action="{{ route('settings.burndown.reset') }}" style="margin-top:12px">
            @csrf
            @method('DELETE')
            <button type="submit" class="button secondary">Use project defaults</button>
        </form>
    @endif
</section>
@can('view planning')
    @include('account.planning-settings', ['milestones' => $planningMilestones, 'error' => $planningError])
@endcan
<script>
    const daysOff = document.querySelector('#burndown-days-off');
    const dateRows = daysOff.querySelector('[data-date-rows]');
    const addDate = daysOff.querySelector('[data-add-date]');

    addDate.addEventListener('click', () => {
        const row = dateRows.firstElementChild.cloneNode(true);
        const input = row.querySelector('input');
        input.value = '';
        dateRows.append(row);
        input.focus();
    });

    dateRows.addEventListener('click', (event) => {
        const removeDate = event.target.closest('[data-remove-date]');
        if (!removeDate) {
            return;
        }

        const row = removeDate.closest('[data-date-row]');
        if (dateRows.children.length === 1) {
            const input = row.querySelector('input');
            input.value = '';
            input.focus();
            return;
        }

        row.remove();
        addDate.focus();
    });
</script>
@endsection
