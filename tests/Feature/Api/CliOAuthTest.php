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
