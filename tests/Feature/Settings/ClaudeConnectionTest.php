<?php

use App\Models\User;
use Laravel\Passport\Passport;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\ClientRepository;

function connectClaude(User $user, string $tokenId): Laravel\Passport\Client
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);

    Passport::token()->forceFill([
        'id' => $tokenId,
        'user_id' => $user->id,
        'client_id' => $client->id,
        'scopes' => ['mcp:read'],
        'revoked' => false,
        'expires_at' => now()->addDay(),
    ])->save();

    return $client;
}

test('the page shows the server url and only the signed-in person\'s connections', function () {
    $user = User::factory()->create();
    connectClaude($user, 'mine');
    connectClaude(User::factory()->create(), 'theirs');

    $this->actingAs($user)
        ->get(route('claude-connections.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/claude')
            ->where('mcpUrl', url('/mcp'))
            ->has('connections', 1)
            ->where('connections.0.name', 'Claude'));
});

test('revoking a connection revokes only that person\'s tokens', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $client = connectClaude($user, 'mine');
    Passport::token()->forceFill([
        'id' => 'theirs', 'user_id' => $other->id, 'client_id' => $client->id,
        'scopes' => ['mcp:read'], 'revoked' => false, 'expires_at' => now()->addDay(),
    ])->save();

    $this->actingAs($user)
        ->delete(route('claude-connections.destroy', $client->id))
        ->assertRedirect();

    expect(Passport::token()->find('mine')->revoked)->toBeTrue()
        ->and(Passport::token()->find('theirs')->revoked)->toBeFalse();
});
