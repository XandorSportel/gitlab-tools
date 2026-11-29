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

        $user = User::query()->where('discord_user_id', $discordId)->first();

        if ($user === null) {
            return response()->json([
                'code' => 'discord_account_not_linked',
                'message' => 'No GitLab Tools account is linked to this Discord user.',
            ], 403);
        }

        abort_unless($user->can('view planning'), 403);
        $request->setUserResolver(fn (): User => $user);

        return $next($request);
    }
}
