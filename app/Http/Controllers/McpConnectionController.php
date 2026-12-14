<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class McpConnectionController extends Controller
{
    public function show(Request $request): Response
    {
        return $this->connectionPage($request);
    }

    public function store(Request $request): Response
    {
        $request->validate(['current_password' => ['required', 'current_password']]);

        $token = bin2hex(random_bytes(32));
        $request->user()->forceFill(['mcp_token_hash' => hash('sha256', $token)])->save();

        return $this->connectionPage($request, $token);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['mcp_token_hash' => null])->save();

        return to_route('settings.mcp.show')->with('status', 'MCP token revoked.');
    }

    private function connectionPage(Request $request, ?string $token = null): Response
    {
        return response()->view('account.mcp', [
            'endpoint' => route('api.mcp'),
            'hasToken' => $request->user()->mcp_token_hash !== null,
            'token' => $token,
        ])->header('Cache-Control', 'no-store');
    }
}
