@extends('layouts.app')

@section('title', 'Add task — GitLab Tools')
@section('header', $gitLabIssue ? 'Sprint Issues' : 'Standalone Tasks')

@section('content')
    <section class="card max-w-2xl" aria-labelledby="add-task">
        <h2 class="section-title" id="add-task">Add task</h2>
        @if ($gitLabIssue)
            <p class="section-copy">#{{ $gitLabIssue['iid'] }} {{ $gitLabIssue['title'] }}</p>
        @endif

        @if ($taskTemplates->isNotEmpty())
            <details class="mb-4" @if ($errors->has('template_ids') || $errors->has('template_ids.*')) open @endif>
                <summary class="disclosure-summary cursor-pointer text-sm font-semibold"><i class="fi fi-rr-angle-right disclosure-icon" aria-hidden="true"></i> Choose standard tasks</summary>
                <form class="mt-3 grid gap-3" method="post" action="{{ route('planning.templates.store', $gitLabIssue['id']) }}">
                    @csrf
                    <ul class="grid gap-2">
                        @foreach ($taskTemplates as $template)
                            <li class="flex flex-wrap items-center justify-between gap-2">
                                <label class="mb-0 flex cursor-pointer items-center gap-2">
                                    <input class="w-auto! accent-orange-600" type="checkbox" name="template_ids[]" value="{{ $template->id }}" @checked(in_array($template->id, (array) old('template_ids', [])))>
                                    {{ $template->title }}
                                </label>
                                <a class="text-sm underline" href="{{ route('planning.create', ['issue' => $gitLabIssue['id'], 'template' => $template->id]) }}#title" aria-label="Customize {{ $template->title }}">Customize</a>
                            </li>
                        @endforeach
                    </ul>
                    <div><button class="primary" type="submit">Add selected tasks</button></div>
                </form>
            </details>
        @endif

        @include('planning.task-form', [
            'suggestedTitle' => $suggestedTitle,
            'action' => $gitLabIssue ? route('planning.store', $gitLabIssue['id']) : route('planning.tasks.store'),
            'task' => null,
            'selectedAssigneeIds' => [],
            'showLinkField' => $gitLabIssue === null,
            'cancelRoute' => $gitLabIssue ? 'planning.index' : 'planning.tasks.index',
        ])
    </section>
@endsection
