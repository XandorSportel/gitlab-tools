@extends('layouts.app')
@section('title', 'MCP connection — GitLab Tools')
@section('header', 'MCP connection')
@section('content')
<div class="page-head">
    <div><h2>Connect an AI client</h2><p>Give Codex or Claude Code read access to GitLab Tools using a personal MCP token.</p></div>
    <a href="{{ route('settings') }}">Back to settings</a>
</div>

<section class="card" style="max-width:760px;margin-bottom:18px">
    <h3 class="section-title">Personal MCP token</h3>

    @if (session('status'))
        <p class="alert success" role="status">{{ session('status') }}</p>
    @endif

    @if ($token)
        <p class="alert success" role="status">Copy this token now. It is shown only once.</p>
        <label for="mcp-token">New MCP token</label>
        <input id="mcp-token" type="text" value="{{ $token }}" readonly autocomplete="off" spellcheck="false">
    @endif

    <p class="section-copy">
        @if ($hasToken)
            An MCP token is active. Creating a new token replaces it for every connected client.
        @else
            Create a token to connect your account.
        @endif
    </p>

    <form class="form-grid" method="post" action="{{ route('settings.mcp.store') }}">
        @csrf
        <div class="full">
            <label for="current_password">Current password</label>
            <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
            @error('current_password')
                <p class="alert" role="alert">{{ $message }}</p>
            @enderror
        </div>
        <div class="full"><button class="primary">{{ $hasToken ? 'Replace token' : 'Create token' }}</button></div>
    </form>

    @if ($hasToken)
        <form method="post" action="{{ route('settings.mcp.destroy') }}" style="margin-top:12px">
            @csrf
            @method('DELETE')
            <button class="button secondary" type="submit">Revoke token</button>
        </form>
    @endif
</section>

<section class="card" style="max-width:760px">
    <h3 class="section-title">Client setup</h3>
    <label for="mcp-endpoint">MCP server URL</label>
    <input id="mcp-endpoint" type="url" value="{{ $endpoint }}" readonly>
    <p class="section-copy">
        Set <code>GITLAB_TOOLS_MCP_TOKEN</code> in the environment where you start your AI client.
        Use an HTTPS address when connecting over a network.
    </p>

    <h4>Codex</h4>
    <p>Add this to your Codex <code>config.toml</code>, then start a new session and check <code>codex mcp list</code>.</p>
    <pre style="overflow:auto"><code>[mcp_servers.gitlab_tools]
url = "{{ $endpoint }}"
bearer_token_env_var = "GITLAB_TOOLS_MCP_TOKEN"</code></pre>

    <h4>Claude Code</h4>
    <p>Merge this server into your project's <code>.mcp.json</code>, then use <code>/mcp</code> to check the connection.</p>
    <pre style="overflow:auto"><code>{
  "mcpServers": {
    "gitlab-tools": {
      "type": "http",
      "url": "{{ $endpoint }}",
      "headers": {
        "Authorization": "Bearer ${GITLAB_TOOLS_MCP_TOKEN}"
      }
    }
  }
}</code></pre>
</section>
@endsection
