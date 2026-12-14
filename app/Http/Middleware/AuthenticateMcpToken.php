<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $user = is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token)
            ? User::query()->where('mcp_token_hash', hash('sha256', $token))->first()
            : null;

        if ($user === null) {
            return response()->json(['message' => 'A valid MCP token is required.'], 401, [
                'WWW-Authenticate' => 'Bearer realm="GitLab Tools"',
            ]);
        }

        $request->setUserResolver(fn (): User => $user);

        return $next($request);
    }
}
