<?php

use App\Models\User;
use Laravel\Passport\Passport;
use Laravel\Passport\ClientRepository;

function registeredClient(int $daysAgo): Laravel\Passport\Client
{
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);
    $client->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

    return $client;
}

test('it deletes only old clients that nobody is connected through', function () {
    $abandoned = registeredClient(30);
    $recent = registeredClient(1);
    $inUse = registeredClient(30);
    Passport::token()->forceFill([
        'id' => 'live', 'user_id' => User::factory()->create()->id, 'client_id' => $inUse->id,
        'scopes' => [], 'revoked' => false, 'expires_at' => now()->addDay(),
    ])->save();

    $this->artisan('oauth:prune-clients')->assertSuccessful();
    expect(Passport::client()->count())->toBe(3);

    $this->artisan('oauth:prune-clients --force')->assertSuccessful();

    expect(Passport::client()->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $inUse->id]);
});
