<?php

use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\ClientRepository;

/**
 * The handshake a connector walks before it can call a tool: 401 →
 * WWW-Authenticate → discovery → registration → consent → token.
 */
const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

beforeEach(function () {
    $this->user = User::factory()->create();
});

/**
 * @return array{verifier: string, challenge: string}
 */
function pkcePair(): array
{
    $verifier = Str::random(64);

    return ['verifier' => $verifier, 'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}

function authorizeUrl(string $clientId, string $challenge, string $scope = 'mcp:use', ?string $state = null): string
{
    return '/oauth/authorize?' . http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => CLAUDE_CALLBACK,
        'response_type' => 'code',
        'scope' => $scope,
        'state' => $state ?? Str::random(40),
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ]);
}

function claudeClient(): Laravel\Passport\Client
{
    return app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', [CLAUDE_CALLBACK], confidential: false);
}

it('points an unauthenticated call at the discovery documents', function () {
    $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

    $response->assertUnauthorized();
    expect($response->headers->get('WWW-Authenticate'))
        ->toContain('Bearer')
        ->toContain('resource_metadata=');
});

it('advertises read and write scopes in both discovery documents', function () {
    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJson([
            'resource' => url('/mcp'),
            'authorization_servers' => [url('/')],
            'scopes_supported' => ['mcp:use', 'mcp:read', 'mcp:write'],
        ]);

    $this->getJson('/.well-known/oauth-authorization-server/mcp')
        ->assertOk()
        ->assertJson([
            'authorization_endpoint' => route('passport.authorizations.authorize'),
            'token_endpoint' => route('passport.token'),
            'registration_endpoint' => url('oauth/register'),
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => ['mcp:use', 'mcp:read', 'mcp:write'],
        ]);
});

it('registers a client for claude.ai', function () {
    $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => [CLAUDE_CALLBACK],
    ])->assertCreated()->assertJsonPath('token_endpoint_auth_method', 'none');
});

it('refuses redirect uris outside the allowed domains', function (array $redirectUris) {
    $this->postJson('/oauth/register', [
        'client_name' => 'Not Claude',
        'redirect_uris' => $redirectUris,
    ])->assertStatus(400)->assertJson(['error' => 'invalid_redirect_uri']);

    $this->assertDatabaseCount('oauth_clients', 0);
})->with([
    'unlisted host' => [['https://attacker.example/callback']],
    'look-alike host' => [['https://claude.ai.evil.com/callback']],
    'embedded credentials' => [['https://user:pass@claude.ai/callback']],
    'custom scheme' => [['cursor://anything/callback']],
    'too many uris' => [array_fill(0, 11, CLAUDE_CALLBACK)],
    'too long a uri' => [[CLAUDE_CALLBACK . '?' . str_repeat('a', 1025)]],
]);

it('reads allowed redirect domains from MCP_REDIRECT_DOMAINS', function () {
    config(['mcp.redirect_domains' => ['https://claude.example']]);

    $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [CLAUDE_CALLBACK]])
        ->assertStatus(400);
    $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.example/cb']])
        ->assertCreated();
});

it('throttles client registration', function () {
    foreach (range(1, 10) as $attempt) {
        $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [CLAUDE_CALLBACK]])->assertCreated();
    }

    $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [CLAUDE_CALLBACK]])
        ->assertTooManyRequests();
});

it('renders the consent screen with a read-only option', function () {
    $client = claudeClient();

    $this->actingAs($this->user)
        ->get(authorizeUrl($client->id, pkcePair()['challenge']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/oauth-authorize')
            ->where('client.name', 'Claude')
            ->where('canReduceToReadOnly', true)
            ->has('authToken')
            ->has('csrfToken'));
});

it('sends a guest through sign in and back to the consent screen', function () {
    $client = claudeClient();
    $url = authorizeUrl($client->id, pkcePair()['challenge']);

    $this->get($url)->assertRedirect();

    $intended = (string) session('url.intended');
    parse_str((string) parse_url($intended, PHP_URL_QUERY), $intendedQuery);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $expectedQuery);

    expect(parse_url($intended, PHP_URL_PATH))->toBe('/oauth/authorize')
        ->and($intendedQuery)->toEqualCanonicalizing($expectedQuery);
});

it('issues a token through the full flow that can call tools', function () {
    $client = claudeClient();
    $pkce = pkcePair();
    $state = Str::random(40);

    $this->actingAs($this->user)->get(authorizeUrl($client->id, $pkce['challenge'], state: $state))->assertOk();
    $approval = $this->actingAs($this->user)->post('/oauth/authorize', ['auth_token' => session('authToken')]);

    $location = $approval->headers->get('Location');
    expect($location)->toStartWith(CLAUDE_CALLBACK)->toContain("state={$state}");
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'redirect_uri' => CLAUDE_CALLBACK,
        'code_verifier' => $pkce['verifier'],
        'code' => $query['code'],
    ])->assertOk()->json('access_token');

    auth()->forgetGuards();

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => "Bearer {$token}",
        'Accept' => 'application/json, text/event-stream',
    ])->assertOk()->assertJsonFragment(['name' => 'match-secret-tool']);
});

it('narrows the grant to read-only when the person asks', function () {
    $client = claudeClient();
    $pkce = pkcePair();

    $this->actingAs($this->user)->get(authorizeUrl($client->id, $pkce['challenge']))->assertOk();
    $approval = $this->actingAs($this->user)->post('/oauth/authorize', [
        'auth_token' => session('authToken'),
        'reduce_to_read_only' => '1',
    ]);
    parse_str((string) parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $query);

    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'redirect_uri' => CLAUDE_CALLBACK,
        'code_verifier' => $pkce['verifier'],
        'code' => $query['code'],
    ])->assertOk()->json('access_token');

    auth()->forgetGuards();
    $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json, text/event-stream'];

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get-started-tool', 'arguments' => []]], $headers)
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'propose-rotation-flags-tool', 'arguments' => ['reason' => 'x', 'app' => 'nope']]], $headers)
        ->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertSee('mcp:write');
});

it('explains a superseded consent page instead of a bare 403', function () {
    $client = claudeClient();
    $url = authorizeUrl($client->id, pkcePair()['challenge']);

    $this->actingAs($this->user)->get($url)->assertOk();
    $staleToken = session('authToken');
    $this->get($url)->assertOk();

    $this->post('/oauth/authorize', ['auth_token' => $staleToken])
        ->assertStatus(409)
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/oauth-authorize-expired'));
});
