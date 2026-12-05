<?php

use App\Models\App;
use App\Models\User;
use App\Enums\UserRole;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\ClientRepository;

const CLI_CALLBACK = 'http://127.0.0.1:53682/callback';

beforeEach(function () {
    $this->owner = User::factory()->create(['role' => UserRole::OWNER]);
    $this->collaborator = User::factory()->create(['role' => UserRole::USER]);

    $this->billing = App::create(['name' => 'Billing']);
    $this->billing->collaborators()->attach($this->collaborator, ['role' => 'user']);
    $this->hidden = App::create(['name' => 'Hidden']);

    $environment = $this->billing->environments()->first();
    $this->billingEnvironment = $environment;
    foreach ([['DB_PASSWORD', 's3cret', false], ['OLD_KEY', 'gone', true]] as [$key, $value, $commented]) {
        $variable = $this->billing->variables()->create(['key' => $key, 'environment_id' => $environment->id, 'is_commented' => $commented]);
        $variable->versions()->create(['value' => $value]);
    }
});

/**
 * @return array{verifier: string, challenge: string}
 */
function cliPkce(): array
{
    $verifier = Str::random(64);

    return ['verifier' => $verifier, 'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}

function cliAuthorizeUrl(string $clientId, string $redirect, string $challenge): string
{
    return '/oauth/authorize?' . http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirect,
        'response_type' => 'code',
        'scope' => 'cli:read',
        'state' => Str::random(40),
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ]);
}

test('a cli:read token lists only the apps the person can see', function () {
    Passport::actingAs($this->collaborator, ['cli:read']);

    $this->getJson('/api/v2/apps')
        ->assertOk()
        ->assertJsonCount(1, 'apps')
        ->assertJsonPath('apps.0.name', 'Billing')
        ->assertJsonPath('apps.0.environments.0.slug', $this->billingEnvironment->slug);
});

test('it reads one environment\'s values, leaving out commented ones', function () {
    Passport::actingAs($this->collaborator, ['cli:read']);

    $this->getJson("/api/v2/apps/{$this->billing->slug}/environments/{$this->billingEnvironment->slug}/variables")
        ->assertOk()
        ->assertJsonPath('variables', [['key' => 'DB_PASSWORD', 'value' => 's3cret']]);
});

test('it refuses apps the person cannot see', function () {
    Passport::actingAs($this->collaborator, ['cli:read']);

    $this->getJson("/api/v2/apps/{$this->hidden->id}/environments/default/variables")->assertForbidden();
});

test('MCP tokens cannot read values', function (array $scopes) {
    Passport::actingAs($this->owner, $scopes);

    $this->getJson('/api/v2/apps')->assertForbidden();
    $this->getJson("/api/v2/apps/{$this->billing->id}/environments/{$this->billingEnvironment->id}/variables")->assertForbidden();
})->with([[['mcp:use']], [['mcp:read', 'mcp:write']]]);

test('requests without a token are refused', function () {
    $this->getJson('/api/v2/apps')->assertUnauthorized();
});

test('MCP discovery does not advertise the CLI scope', function () {
    expect($this->getJson('/.well-known/oauth-authorization-server/mcp')->json('scopes_supported'))->not->toContain('cli:read');
});

test('the CLI signs in through the browser and can then read values', function () {
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Envault CLI', [CLI_CALLBACK], confidential: false);
    $pkce = cliPkce();

    $this->actingAs($this->collaborator)
        ->get(cliAuthorizeUrl($client->id, CLI_CALLBACK, $pkce['challenge']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/oauth-authorize')
            ->where('readsValues', true)
            ->where('valuesRefused', false)
            ->where('canReduceToReadOnly', false));

    $approval = $this->actingAs($this->collaborator)->post('/oauth/authorize', ['auth_token' => session('authToken')]);
    parse_str((string) parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $query);

    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'redirect_uri' => CLI_CALLBACK,
        'code_verifier' => $pkce['verifier'],
        'code' => $query['code'],
    ])->assertOk()->json('access_token');

    auth()->forgetGuards();

    $this->withToken($token)->getJson('/api/v2/user')->assertOk()->assertJsonPath('email', $this->collaborator->email);
    $this->withToken($token)->getJson('/api/v2/apps')->assertOk()->assertJsonCount(1, 'apps');
});

test('a hosted client asking to read values cannot be approved', function () {
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Not the CLI', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);

    $this->actingAs($this->owner)
        ->get(cliAuthorizeUrl($client->id, 'https://claude.ai/api/mcp/auth_callback', cliPkce()['challenge']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('valuesRefused', true));

    $this->actingAs($this->owner)
        ->post('/oauth/authorize', ['auth_token' => session('authToken')])
        ->assertForbidden();
});

/**
 * Starts a device-flow sign-in as `envault login` does.
 *
 * @return array{device_code: string, user_code: string, verification_uri: string, verification_uri_complete: string, interval: int}
 */
function cliDeviceCode(string $clientId, string $scope = 'cli:read'): array
{
    return test()->postJson('/oauth/device/code', ['client_id' => $clientId, 'scope' => $scope])->assertOk()->json();
}

function cliDeviceToken(string $clientId, string $deviceCode): Illuminate\Testing\TestResponse
{
    return test()->postJson('/oauth/token', [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        'client_id' => $clientId,
        'device_code' => $deviceCode,
    ]);
}

test('the CLI learns how to sign in without a token', function () {
    $first = $this->getJson('/api/v2/cli')
        ->assertOk()
        ->assertJsonPath('scope', 'cli:read')
        ->assertJsonPath('device_authorization_endpoint', url('/oauth/device/code'))
        ->assertJsonPath('verification_uri', url('/oauth/device'))
        ->json('client_id');

    expect($this->getJson('/api/v2/cli')->json('client_id'))->toBe($first);
});

test('the CLI signs in with a code approved in the browser and can then read values', function () {
    $clientId = $this->getJson('/api/v2/cli')->json('client_id');
    $device = cliDeviceCode($clientId);

    cliDeviceToken($clientId, $device['device_code'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'authorization_pending');

    $this->actingAs($this->collaborator)
        ->get('/oauth/device?user_code=' . $device['user_code'])
        ->assertRedirect();

    $this->actingAs($this->collaborator)
        ->get('/oauth/device/authorize?user_code=' . $device['user_code'])
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/oauth-authorize')
            ->where('action', '/oauth/device/authorize')
            ->where('userCode', $device['user_code'])
            ->where('readsValues', true)
            ->where('valuesRefused', false));

    $this->actingAs($this->collaborator)
        ->post('/oauth/device/authorize', ['auth_token' => session('authToken')])
        ->assertRedirect('/oauth/device')
        ->assertSessionHas('status', 'authorization-approved');

    $this->travel(6)->seconds();
    $token = cliDeviceToken($clientId, $device['device_code'])->assertOk()->json('access_token');

    auth()->forgetGuards();

    $this->withToken($token)->getJson('/api/v2/apps')->assertOk()->assertJsonCount(1, 'apps');
});

test('a denied device code never gets a token', function () {
    $clientId = $this->getJson('/api/v2/cli')->json('client_id');
    $device = cliDeviceCode($clientId);

    $this->actingAs($this->collaborator)->get('/oauth/device/authorize?user_code=' . $device['user_code']);
    $this->actingAs($this->collaborator)
        ->delete('/oauth/device/authorize', ['auth_token' => session('authToken')])
        ->assertSessionHas('status', 'authorization-denied');

    $this->travel(6)->seconds();
    cliDeviceToken($clientId, $device['device_code'])->assertUnauthorized()->assertJsonPath('error', 'access_denied');
});

test('other device clients cannot be given access to values', function () {
    $other = app(ClientRepository::class)->createDeviceAuthorizationGrantClient('Not the CLI', confidential: false);
    $device = cliDeviceCode($other->id);

    $this->actingAs($this->collaborator)
        ->get('/oauth/device/authorize?user_code=' . $device['user_code'])
        ->assertInertia(fn (AssertableInertia $page) => $page->where('valuesRefused', true));

    $this->actingAs($this->collaborator)
        ->post('/oauth/device/authorize', ['auth_token' => session('authToken')])
        ->assertForbidden();
});

test('an unknown code sends the person back to try again', function () {
    $this->actingAs($this->collaborator)
        ->get('/oauth/device/authorize?user_code=BCDF-GHJK')
        ->assertRedirect('/oauth/device')
        ->assertSessionHasErrors('user_code');
});

test('the code page shows the approved state', function () {
    $this->withSession(['status' => 'authorization-approved'])
        ->get('/oauth/device')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/oauth-device')
            ->where('status', 'authorization-approved'));
});
