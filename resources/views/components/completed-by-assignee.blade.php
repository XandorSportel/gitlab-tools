@props(['groups'])

@forelse($groups as $group)
    <details class="border-t border-[var(--line)] py-3">
        <summary class="disclosure-summary cursor-pointer">
            <i class="fi fi-rr-angle-right disclosure-icon" aria-hidden="true"></i>
            {{ $group['name'] }}
            <span class="badge">{{ count($group['issues']) }} {{ count($group['issues']) === 1 ? 'issue' : 'issues' }}</span>
            <span class="badge">{{ $group['points'] }} story points</span>
        </summary>
        @foreach($group['issues'] as $issue)
            <div class="issue mt-2">
                <span class="muted">#{{ $issue['iid'] }}</span>
                <div class="min-w-0 break-words">
                    <a href="{{ $issue['web_url'] }}" target="_blank" rel="noopener">{{ $issue['title'] }}</a>
                    @if($issue['completedOn'])
                        <div class="muted">Completed on <time datetime="{{ $issue['completedOn'] }}">{{ $issue['completedOn'] }}</time></div>
                    @endif
                    @if($issue['sharedWith'] !== [])
                        <div class="muted">{{ implode(', ', $issue['sharedWith']) }}</div>
                    @endif
                </div>
                <span class="badge">{{ $issue['points'] }} SP</span>
            </div>
        @endforeach
    </details>
@empty
    <p class="muted">No completed issues.</p>
@endforelse
