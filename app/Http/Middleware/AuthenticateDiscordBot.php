<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDiscordBot
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = config('services.discord.token');

        abort_unless(is_string($token) && $token !== '' && hash_equals($token, $request->bearerToken() ?? ''), 401);

        $discordId = $request->header('X-Discord-User');
        abort_unless(is_string($discordId) && preg_match('/^[0-9]{17,20}$/D', $discordId), 403);

        $userId = config('services.discord.users')[$discordId] ?? null;
        $user = filter_var($userId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
            ? User::find($userId)
            : null;

        abort_unless($user?->can('view planning'), 403);
        $request->setUserResolver(fn (): User => $user);

        return $next($request);
    }
}
