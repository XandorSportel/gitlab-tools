<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DiscordAccountControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string DiscordId = '12345678901234567890';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.discord.oauth.client_id' => 'example-id',
            'services.discord.oauth.client_secret' => 'example-secret',
            'services.discord.oauth.redirect_uri' => 'https://example.test/profile/discord/callback',
        ]);
        Http::preventStrayRequests();
    }

    public function test_an_authenticated_user_can_link_and_disconnect_discord(): void
    {
        $this->fakeDiscord();
        $user = User::factory()->create();
        $state = $this->startLink($user);

        $this->get(route('profile.discord.callback', ['state' => $state, 'code' => 'test-code']))
            ->assertRedirect(route('profile'))->assertSessionHas('status', 'Discord account linked.');
        $this->assertSame(self::DiscordId, $user->fresh()->discord_user_id);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://discord.com/api/v10/users/@me'
            && $request->hasHeader('Authorization', 'Bearer test-access-token'));

        $this->delete(route('profile.discord.disconnect'))->assertRedirect(route('profile'));
        $this->assertNull($user->fresh()->discord_user_id);

        $this->get(route('profile.discord.callback', ['state' => $state, 'code' => 'test-code']))
            ->assertSessionHasErrors();
        Http::assertSentCount(2);
    }

    public function test_the_callback_rejects_invalid_expired_or_cross_account_state(): void
    {
        [$user, $otherUser] = User::factory()->count(2)->create();
        $this->startLink($user);
        $this->get(route('profile.discord.callback', ['state' => 'invalid', 'code' => 'test-code']))
            ->assertSessionHasErrors();

        $state = $this->startLink($user);
        $this->travel(11)->minutes();
        $this->get(route('profile.discord.callback', ['state' => $state, 'code' => 'test-code']))
            ->assertSessionHasErrors();
        $this->travelBack();

        $state = $this->startLink($user);
        $this->actingAs($otherUser)
            ->get(route('profile.discord.callback', ['state' => $state, 'code' => 'test-code']))
            ->assertSessionHasErrors();
        Http::assertNothingSent();
    }

    public function test_a_discord_id_cannot_be_linked_to_two_users(): void
    {
        $this->fakeDiscord();
        $owner = User::factory()->create();
        $owner->forceFill(['discord_user_id' => self::DiscordId])->save();
        $user = User::factory()->create();
        $state = $this->startLink($user);

        $this->get(route('profile.discord.callback', ['state' => $state, 'code' => 'test-code']))
            ->assertSessionHasErrors();
        $this->assertNull($user->fresh()->discord_user_id);
        $this->assertSame(self::DiscordId, $owner->fresh()->discord_user_id);
    }

    public function test_guests_cannot_manage_links(): void
    {
        $this->post(route('profile.discord.connect'))->assertRedirect(route('login'));
        $this->get(route('profile.discord.callback'))->assertRedirect(route('login'));
        $this->delete(route('profile.discord.disconnect'))->assertRedirect(route('login'));
    }

    private function startLink(User $user): string
    {
        $response = $this->actingAs($user)->post(route('profile.discord.connect'))->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringStartsWith('https://discord.com/oauth2/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('identify', $query['scope']);
        $this->assertSame(config('services.discord.oauth.redirect_uri'), $query['redirect_uri']);

        return $query['state'];
    }

    private function fakeDiscord(): void
    {
        Http::fake([
            'https://discord.com/api/v10/oauth2/token' => Http::response(['access_token' => 'test-access-token']),
            'https://discord.com/api/v10/users/@me' => Http::response(['id' => self::DiscordId]),
        ]);
    }
}
