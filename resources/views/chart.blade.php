@extends('layouts.app')
@section('title', $milestoneData['title'].' — Burndown')
@section('header', 'Burndown charts')
@section('content')
    <div class="page-head"><div><h2>{{ $milestoneData['title'] }}</h2><p>{{ $milestoneData['start_date'] }} <i class="fi fi-rr-arrow-right" aria-hidden="true"></i> {{ $milestoneData['due_date'] }}</p></div></div>
    <div class="toolbar">
        <a class="button secondary items-center gap-2" href="{{ route('burndown.index') }}"><i class="fi fi-rr-arrow-left" aria-hidden="true"></i> All milestones</a>
        <form method="get">
            <label for="metric" style="margin:0">Measure by</label>
            <select id="metric" name="metric" onchange="this.form.submit()">
                <option value="count" @selected($metric === 'count')>Issue count</option>
                <option value="weight" @selected($metric === 'weight')>Issue weight</option>
                <option value="story_points" @selected($metric === 'story_points')>Story points</option>
            </select>
        </form>
    </div>
    <div class="stats min-[821px]:grid-cols-5!">
        <div class="stat"><span>Initial scope</span><strong>{{ $chart['initial'] }}</strong></div>
        <div class="stat"><span>Completed</span><strong>{{ $chart['completed'] }}</strong></div>
        <div class="stat"><span>Remaining</span><strong>{{ $chart['remaining'] }}</strong></div>
        <div class="stat"><span>Scope added</span><strong>+{{ $chart['scope_added'] }}</strong></div>
        <div class="stat"><span>Ideal remaining today</span><strong>{{ isset($chart['idealToday']) ? floor($chart['idealToday']) : '—' }}</strong></div>
    </div>
    <section class="card">
        <h3 class="section-title">Burndown trajectory</h3>
        @unless ($burndownSettings['hideChartText'])
            <p class="section-copy">Daily remaining work compared with the ideal trajectory.</p>
            <div class="section-copy">
                Working days ({{ $burndownSettings['personalWorkdays'] ? 'personal' : 'project default' }}):
                {{ implode(', ', array_intersect_key(\App\Models\User::WEEKDAY_NAMES, array_flip($burndownSettings['workdays']))) }}<br>
                Completion labels ({{ $burndownSettings['personalLabels'] ? 'personal' : 'project default' }}):
                {{ implode(', ', $burndownSettings['completedLabels']) ?: 'Closed issues only' }}.
                <a href="{{ route('settings') }}">Settings</a>
            </div>
        @endunless
        <label class="flex items-center gap-2">
            <input id="burndown-day-guides" class="w-auto!" type="checkbox">
            Show daily grid lines
        </label>
        <div class="chart-wrap" style="overflow-x:auto" tabindex="0" role="region" aria-label="Burndown timeline">
            <svg id="burndown" class="chart" role="img" aria-label="Burndown chart"></svg>
        </div>
        <div class="legend" style="flex-wrap:wrap;overflow-wrap:anywhere"><span><i class="dot" style="background:#6d45e6"></i>Actual remaining</span><span><i class="dot" style="background:#c8cedb"></i>Ideal trajectory</span>
            @foreach($chart['labelLines'] as $line)
                <span><i class="dot" data-line-color style="background:hsl({{ (168 + $loop->index * 137) % 360 }} 72% 38%)"></i>{{ $line['label'] }}</span>
            @endforeach
            @if($softDeadlineDay !== null)
                <span><i class="dot" style="background:#c24132"></i>Soft deadline</span>
            @endif
        </div>
    </section>
    <section class="card issues">
        <h3 class="section-title">Completed by assignee</h3>
        <x-completed-by-assignee :groups="$completedByAssignee" />
    </section>
    <section class="card issues">
        <h3 class="section-title">Open issues by assignee</h3>
        @forelse($openIssuesByAssignee as $group)
            <details class="border-t border-[var(--line)] py-3">
                <summary class="disclosure-summary cursor-pointer">
                    <i class="fi fi-rr-angle-right disclosure-icon" aria-hidden="true"></i>
                    {{ $group['name'] }}
                    <span class="badge">{{ $group['count'] }} {{ $group['count'] === 1 ? 'issue' : 'issues' }}</span>
                    <span class="badge">{{ $group['points'] }} story points</span>
                </summary>
                @foreach($group['labels'] as $label => $labelIssues)
                    <h4>{{ $label }}</h4>
                    @foreach($labelIssues as $issue)
                        <div class="issue">
                            <span class="muted">#{{ $issue['iid'] }}</span>
                            <a href="{{ $issue['web_url'] }}" target="_blank" rel="noopener">{{ $issue['title'] }}</a>
                        </div>
                    @endforeach
                @endforeach
            </details>
        @empty
            @if($burndownSettings['openIssueLabels'] === [])
                <p class="muted">Choose labels under <a href="{{ route('settings') }}#open_issue_labels">Open issues by assignee labels</a> in Settings.</p>
            @else
                <p class="muted">No open issues with the selected labels.</p>
            @endif
        @endforelse
    </section>
    @if($chart['dailyChanges'] !== [])
        <section class="card issues">
            <h3 class="section-title">Daily changes</h3>
            <p class="section-copy">Select a chart point or choose a date to see changes between daily snapshots.</p>
            <label for="burndown-day">Date</label>
            <select id="burndown-day">
                @foreach($chart['dailyChanges'] as $day => $changes)
                    <option value="{{ $day }}" @selected($loop->last)>{{ $chart['labels'][$day] }}</option>
                @endforeach
            </select>
            <div aria-live="polite">
                @foreach($chart['dailyChanges'] as $day => $changes)
                    <div data-day-details="{{ $day }}" @if(!$loop->last) hidden @endif>
                        <p>Actual remaining: {{ $chart['actual'][$day] }}</p>
                        @foreach($chart['labelLines'] as $line)
                            <p>{{ $line['label'] }} remaining: {{ $line['values'][$day] }}</p>
                        @endforeach
                        @forelse($changes as $change)
                            @php($changedIssue = $issues[$change['issue']])
                            <div class="issue">
                                <span>#{{ $changedIssue['iid'] }}</span>
                                <a href="{{ $changedIssue['web_url'] }}" target="_blank" rel="noopener">{{ $changedIssue['title'] }}</a>
                                <span>{{ implode(' · ', $change['events']) }}</span>
                            </div>
                        @empty
                            <p class="muted">No issue changes recorded for this date.</p>
                        @endforelse
                    </div>
                @endforeach
            </div>
        </section>
    @endif
    <section class="card issues" aria-labelledby="sprint-health-heading">
        <h3 id="sprint-health-heading" class="section-title">Sprint health check</h3>
        <p class="section-copy">An issue can appear in more than one category.</p>
        @foreach([
            'missing' => 'No story-point label',
            'conflicting' => 'Multiple story-point labels',
            'openCompleted' => 'Counted as completed and still open in GitLab',
        ] as $category => $heading)
            <details style="padding:12px 0;border-top:1px solid var(--line)">
                <summary class="disclosure-summary cursor-pointer"><i class="fi fi-rr-angle-right disclosure-icon" aria-hidden="true"></i> {{ $heading }} <span class="badge">{{ count($healthCheck[$category]) }}</span></summary>
                @forelse($healthCheck[$category] as $issue)
                    <div class="issue" style="margin-top:8px">
                        <span>#{{ $issue['iid'] }}</span>
                        <a href="{{ $issue['web_url'] }}" target="_blank" rel="noopener">{{ $issue['title'] }}</a>
                        <span class="muted">{{ implode(', ', $issue['labels'] ?? []) }}</span>
                    </div>
                @empty
                    <p class="muted">No matching issues.</p>
                @endforelse
            </details>
        @endforeach
    </section>
    <section class="card issues">
        <h3 class="section-title">Milestone scope</h3><p class="section-copy">{{ count($issues) }} issues</p>
        @foreach($issues as $issue)
            <div class="issue"><span class="muted">#{{ $issue['iid'] }}</span><a href="{{ $issue['web_url'] }}" target="_blank" rel="noopener">{{ $issue['title'] }}</a><span class="badge">{{ $issue['state'] }}{{ $metric === 'weight' ? ' · '.($issue['weight'] ?? 0).' pts' : '' }}</span></div>
        @endforeach
    </section>
@endsection
@push('scripts')
<script>
(() => {
  const data = {{ Illuminate\Support\Js::from(\Illuminate\Support\Arr::only($chart, ['labels', 'ideal', 'actual', 'workingDays', 'labelLines'])) }};
  const svg = document.getElementById('burndown');
  const chartWrap = svg.parentElement;
  const dayGuides = document.getElementById('burndown-day-guides');
  const deadlineDay = {{ Illuminate\Support\Js::from($softDeadlineDay) }};
  const daySelect = document.getElementById('burndown-day');
  const dayDetails = document.querySelectorAll('[data-day-details]');

  const showDay = (day) => {
    daySelect.value = day;
    dayDetails.forEach((details) => {
      details.hidden = details.dataset.dayDetails !== day;
    });
  };
  daySelect?.addEventListener('change', () => showDay(daySelect.value));
  svg.addEventListener('click', (event) => {
    const point = event.target.closest('[data-chart-day]');
    if (point && daySelect) {
      showDay(point.dataset.chartDay);
      daySelect.focus();
    }
  });
  const colors = Array.from(document.querySelectorAll('[data-line-color]'), dot => dot.style.backgroundColor);
  const draw = () => {
    const h = 390, pad = {l:48,r:32,t:32,b:45};
    const labelSpacing = 48;
    const fullWidth = pad.l + pad.r + labelSpacing * (data.labels.length - 1);
    const labelStep = chartWrap.clientWidth < fullWidth ? 2 : 1;
    const minimumWidth = pad.l + pad.r + labelSpacing * (data.labels.length - 1) / labelStep;
    const w = Math.max(chartWrap.clientWidth, minimumWidth);
    svg.style.width = `${w}px`;
    const max = Math.max(1, ...data.ideal, ...data.actual, ...data.labelLines.map(line => Math.max(0, ...line.values)));
    const x = i => pad.l + i * (w-pad.l-pad.r) / Math.max(1,data.labels.length-1);
    const y = v => pad.t + (max-v) * (h-pad.t-pad.b) / max;
    const path = vals => vals.map((v,i) => v===null ? null : `${i && vals[i-1]!==null?'L':'M'}${x(i).toFixed(1)},${y(v).toFixed(1)}`).filter(Boolean).join(' ');
    let html = '';
    data.workingDays.forEach((workingDay, index) => {
      if (workingDay) {
        return;
      }
      const left = x(Math.max(0, index - 1));
      const right = data.workingDays.length === 1 ? w - pad.r : x(index);
      html += `<rect x="${left}" y="${pad.t}" width="${right - left}" height="${h - pad.t - pad.b}" fill="#eef0f4"/>`;
    });
    for(let i=0;i<=4;i++){ const value=max*(1-i/4), yy=pad.t+i*(h-pad.t-pad.b)/4; html+=`<line x1="${pad.l}" y1="${yy}" x2="${w-pad.r}" y2="${yy}" stroke="#e9ecf2"/><text x="${pad.l-10}" y="${yy+4}" text-anchor="end" fill="#7a8497" font-size="11">${Math.round(value*10)/10}</text>` }
    if (dayGuides.checked) {
      data.labels.forEach((_, index) => {
        const dayX = x(index);
        html += `<line x1="${dayX}" y1="${pad.t}" x2="${dayX}" y2="${h - pad.b}" stroke="#c8cedb" stroke-dasharray="2 4"/>`;
      });
    }
    if (deadlineDay !== null) {
      const deadlineX = x(deadlineDay);
      html += `<line x1="${deadlineX}" y1="${pad.t}" x2="${deadlineX}" y2="${h - pad.b}" stroke="#c24132" stroke-width="2" stroke-dasharray="6 4"><title>Soft deadline: ${data.labels[deadlineDay]}</title></line>`;
    }
    data.labels.forEach((label, index) => {
      if (index % labelStep === 0) {
        html += `<text x="${x(index)}" y="${h-16}" text-anchor="middle" fill="#7a8497" font-size="11">${label}</text>`;
      }
    });
    html += `<path d="${path(data.ideal)}" fill="none" stroke="#c8cedb" stroke-width="2" stroke-dasharray="6 6"/><path d="${path(data.actual)}" fill="none" stroke="#6d45e6" stroke-width="4" stroke-linejoin="round" stroke-linecap="round"/>`;
    data.labelLines.forEach(({values}, index) => {
      html += `<path d="${path(values)}" fill="none" stroke="${colors[index]}" stroke-width="2.5" stroke-linejoin="round"/>`;
      values.forEach((value, day) => {
        if (value !== null) {
          html += `<circle data-chart-day="${day}" cx="${x(day)}" cy="${y(value)}" r="4" fill="${colors[index]}" style="cursor:pointer"><title>${data.labels[day]}: ${value}</title></circle>`;
        }
      });
    });
    data.actual.forEach((v, i) => {
      if (v !== null) {
        html += `<g data-chart-day="${i}" style="cursor:pointer">
          <circle cx="${x(i)}" cy="${y(v)}" r="12" fill="transparent"/>
          <circle cx="${x(i)}" cy="${y(v)}" r="3.5" fill="#fff" stroke="#6d45e6" stroke-width="2"/>
          <title>${data.labels[i]}: ${v}</title>
        </g>`;
      }
    });
    svg.setAttribute('viewBox',`0 0 ${w} ${h}`); svg.innerHTML=html;
  };
  draw();
  dayGuides.addEventListener('change', draw);
  window.addEventListener('resize', draw);
})();
</script>
@endpush
