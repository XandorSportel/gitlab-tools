<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DiscordAccountController extends Controller
{
    private const string SessionKey = 'discord_link';

    public function connect(Request $request): RedirectResponse
    {
        if ($request->user()->discord_user_id !== null) {
            return redirect()->route('profile')->withErrors('Disconnect your current Discord account first.');
        }

        $oauth = $this->oauthSettings();
        $state = Str::random(64);

        $request->session()->put(self::SessionKey, [
            'state' => $state,
            'user_id' => $request->user()->getKey(),
            'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return redirect()->away('https://discord.com/oauth2/authorize?'.http_build_query([
            'client_id' => $oauth['client_id'],
            'redirect_uri' => $oauth['redirect_uri'],
            'response_type' => 'code',
            'scope' => 'identify',
            'state' => $state,
        ], encoding_type: PHP_QUERY_RFC3986));
    }

    public function callback(Request $request): RedirectResponse
    {
        $attempt = $request->session()->pull(self::SessionKey);
        $state = $request->query('state');
        $code = $request->query('code');

        if (! is_array($attempt) || $attempt['user_id'] !== $request->user()->getKey()
            || $attempt['expires_at'] <= now()->timestamp
            || ! is_string($state) || ! hash_equals($attempt['state'], $state)) {
            return redirect()->route('profile')->withErrors('This Discord link has expired. Start again from your profile.');
        }

        if (! is_string($code) || $code === '') {
            return redirect()->route('profile')->withErrors('Discord account linking was cancelled.');
        }

        $oauth = $this->oauthSettings();

        try {
            $tokenResponse = Http::asForm()->acceptJson()->withoutRedirecting()->timeout(10)
                ->withBasicAuth($oauth['client_id'], $oauth['client_secret'])
                ->post('https://discord.com/api/v10/oauth2/token', [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $oauth['redirect_uri'],
                ]);

            $accessToken = $tokenResponse->successful() ? $tokenResponse->json('access_token') : null;

            if (! is_string($accessToken) || $accessToken === '') {
                return redirect()->route('profile')->withErrors('Discord could not verify your account. Try again.');
            }

            $identity = Http::acceptJson()->withoutRedirecting()->timeout(10)->withToken($accessToken)
                ->get('https://discord.com/api/v10/users/@me');
            $discordId = $identity->successful() ? $identity->json('id') : null;
        } catch (ConnectionException) {
            return redirect()->route('profile')->withErrors('Discord is temporarily unavailable. Try again.');
        }

        if (! is_string($discordId) || ! preg_match('/^[0-9]{17,20}$/D', $discordId)) {
            return redirect()->route('profile')->withErrors('Discord could not verify your account. Try again.');
        }

        try {
            $linked = User::query()->whereKey($request->user()->getKey())->whereNull('discord_user_id')
                ->update(['discord_user_id' => $discordId]);
        } catch (UniqueConstraintViolationException) {
            return redirect()->route('profile')->withErrors('This Discord account is already linked to another GitLab Tools account.');
        }

        if (! $linked) {
            return redirect()->route('profile')->withErrors('Your GitLab Tools account already has a Discord account linked.');
        }

        return redirect()->route('profile')->with('status', 'Discord account linked.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SessionKey);
        $request->user()->forceFill(['discord_user_id' => null])->save();

        return redirect()->route('profile')->with('status', 'Discord account disconnected.');
    }

    /** @return array{client_id: string, client_secret: string, redirect_uri: string} */
    private function oauthSettings(): array
    {
        $settings = config('services.discord.oauth');
        abort_if(blank($settings['client_id']) || blank($settings['client_secret']) || blank($settings['redirect_uri']), 503);

        return $settings;
    }
}
