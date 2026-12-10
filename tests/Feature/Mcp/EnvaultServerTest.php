<?php

use App\Models\App;
use App\Models\User;
use App\Enums\UserRole;
use App\Models\Variable;
use App\Enums\RotationSource;
use Laravel\Passport\Passport;
use App\Models\RotationRequest;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Queue;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PersonalAccessTokenFactory;

beforeEach(function () {
    Queue::fake();

    $this->owner = User::factory()->create(['role' => UserRole::OWNER]);
    $this->collaborator = User::factory()->create(['role' => UserRole::USER]);

    $this->billing = App::create(['name' => 'Billing']);
    $this->billing->collaborators()->attach($this->collaborator, ['role' => 'user']);
    $this->billingEnv = $this->billing->environments()->value('environments.id');

    $this->hidden = App::create(['name' => 'Hidden']);
    $this->hiddenEnv = $this->hidden->environments()->value('environments.id');
});

function mcpVariable(App $app, int $environmentId, string $key, string ...$values): Variable
{
    $variable = $app->variables()->create(['key' => $key, 'environment_id' => $environmentId]);

    foreach ($values as $value) {
        $variable->versions()->create(['value' => $value]);
    }

    return $variable;
}

/**
 * @param  array<string, mixed>  $arguments
 */
function callTool(string $tool, array $arguments = []): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ], ['Accept' => 'application/json, text/event-stream']);
}

it('rejects GET with 405', function () {
    $this->get('/mcp')->assertStatus(405);
});

it('does not accept a Sanctum token', function () {
    $token = $this->owner->createToken('cli')->plainTextToken;

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => "Bearer {$token}",
        'Accept' => 'application/json, text/event-stream',
    ])->assertUnauthorized();
});

it('refuses Passport personal access tokens', function () {
    app(ClientRepository::class)->createPersonalAccessGrantClient('Personal access', 'users');
    $token = app(PersonalAccessTokenFactory::class)->make($this->owner->id, 'pasted', ['mcp:use'], 'users')->accessToken;

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Authorization' => "Bearer {$token}",
        'Accept' => 'application/json, text/event-stream',
    ])->assertForbidden()->assertSee('OAuth');
});

it('advertises the Envault icon in serverInfo', function () {
    Passport::actingAs($this->owner, ['mcp:read']);

    $response = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1.0']],
    ], ['Accept' => 'application/json, text/event-stream']);

    $response->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Envault')
        ->assertJsonPath('result.serverInfo.icons.0.mimeType', 'image/png');
    expect($response->json('result.serverInfo.icons.0.src'))->toEndWith('/mcp-icon.png');
});

it('lists every tool named in the instructions', function () {
    Passport::actingAs($this->owner, ['mcp:use']);

    $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Accept' => 'application/json, text/event-stream']);
    $advertised = collect($response->json('result.tools'))->pluck('name')->all();

    expect($advertised)->toEqualCanonicalizing([
        'get-started-tool', 'list-apps-tool', 'list-variables-tool', 'match-secret-tool',
        'list-rotation-requests-tool', 'propose-rotation-flags-tool', 'apply-rotation-flags-tool',
        'propose-secret-generation-tool', 'apply-secret-generation-tool',
    ]);

    $instructions = (new ReflectionClass(\App\Mcp\Servers\EnvaultServer::class))
        ->getAttributes(Laravel\Mcp\Server\Attributes\Instructions::class)[0]->getArguments()[0];
    preg_match_all('/[a-z]+(?:-[a-z]+)*-(?:tool|prompt)/', $instructions, $mentioned);

    expect(array_diff($mentioned[0], [...$advertised, 'found-a-secret-prompt']))->toBe([]);
});

it('only shows a collaborator the apps they belong to', function () {
    Passport::actingAs($this->collaborator, ['mcp:read']);

    $apps = callTool('list-apps-tool')->assertOk()->json('result.structuredContent.apps');

    expect(collect($apps)->pluck('name')->all())->toBe(['Billing']);
});

it('lists keys without values', function () {
    mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'sk_live_value');
    Passport::actingAs($this->collaborator, ['mcp:read']);

    $response = callTool('list-variables-tool', ['app' => $this->billing->slug])->assertOk();

    expect($response->json('result.structuredContent.variables.0.key'))->toBe('STRIPE_SECRET')
        ->and($response->json('result.structuredContent.variables.0.looks_secret'))->toBeTrue()
        ->and($response->getContent())->not->toContain('sk_live_value');
});

it('matches a leaked value by hash and says whether it is still live', function () {
    $variable = mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'sk_live_old', 'sk_live_current');
    Passport::actingAs($this->collaborator, ['mcp:read']);

    $response = callTool('match-secret-tool', ['sha256_hashes' => [hash('sha256', 'sk_live_current'), hash('sha256', 'sk_live_old'), hash('sha256', 'unknown')]])
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    $results = collect($response->json('result.structuredContent.results'))->keyBy('sha256');

    expect($results[hash('sha256', 'sk_live_current')]['matches'][0])->toMatchArray(['variable_id' => $variable->id, 'status' => 'current'])
        ->and($results[hash('sha256', 'sk_live_old')]['matches'][0]['status'])->toBe('previous')
        ->and($results[hash('sha256', 'unknown')]['matched'])->toBeFalse()
        ->and($response->getContent())->not->toContain('sk_live_current');
});

it('does not reveal matches in apps the person cannot see', function () {
    mcpVariable($this->hidden, $this->hiddenEnv, 'APP_KEY', 'base64:hidden');
    Passport::actingAs($this->collaborator, ['mcp:read']);

    callTool('match-secret-tool', ['sha256_hashes' => [hash('sha256', 'base64:hidden')]])
        ->assertOk()
        ->assertJsonPath('result.structuredContent.results.0.matched', false);
});

it('refuses raw values passed as hashes', function () {
    Passport::actingAs($this->collaborator, ['mcp:read']);

    callTool('match-secret-tool', ['sha256_hashes' => ['sk_live_not_a_hash']])
        ->assertOk()
        ->assertJsonPath('result.isError', true);
});

it('flags a leaked secret only after propose then apply', function () {
    $variable = mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'sk_live_leaked');
    Passport::actingAs($this->collaborator, ['mcp:use']);

    $proposal = callTool('propose-rotation-flags-tool', [
        'reason' => 'Committed in a1b2c3d',
        'sha256_hashes' => [hash('sha256', 'sk_live_leaked')],
    ])->assertOk()->json('result.structuredContent');

    expect($proposal['will_flag'][0]['variable_id'])->toBe($variable->id)
        ->and(RotationRequest::count())->toBe(0);

    callTool('apply-rotation-flags-tool', ['generation_id' => $proposal['generation_id']])
        ->assertOk()
        ->assertJsonPath('result.isError', false);

    $request = RotationRequest::sole();
    expect($request->source)->toBe(RotationSource::MCP)
        ->and($request->requested_by)->toBe($this->collaborator->id)
        ->and($request->reason)->toBe('Committed in a1b2c3d');
});

it('does not flag a variable whose leaked value was already rotated', function () {
    mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'sk_live_leaked', 'sk_live_fresh');
    Passport::actingAs($this->collaborator, ['mcp:use']);

    $proposal = callTool('propose-rotation-flags-tool', [
        'reason' => 'Old log',
        'sha256_hashes' => [hash('sha256', 'sk_live_leaked')],
    ])->assertOk()->json('result.structuredContent');

    expect($proposal['will_flag'])->toBe([])
        ->and($proposal['skipped'])->toHaveCount(1)
        ->and($proposal['generation_id'])->toBeNull();
});

it('refuses the whole proposal and lists every problem', function () {
    $visible = mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'a');
    $hidden = mcpVariable($this->hidden, $this->hiddenEnv, 'APP_KEY', 'b');
    Passport::actingAs($this->collaborator, ['mcp:use']);

    $response = callTool('propose-rotation-flags-tool', ['reason' => 'Leak', 'variable_ids' => [$visible->id, $hidden->id, 999999]])
        ->assertOk()
        ->assertJsonPath('result.isError', true);

    expect($response->getContent())->toContain((string) $hidden->id)->toContain('999999');
});

it('applies a proposal only once and only for its author', function () {
    mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'sk_live_leaked');
    Passport::actingAs($this->collaborator, ['mcp:use']);
    $generationId = callTool('propose-rotation-flags-tool', ['reason' => 'Leak', 'app' => $this->billing->slug])
        ->json('result.structuredContent.generation_id');

    Passport::actingAs($this->owner, ['mcp:use']);
    callTool('apply-rotation-flags-tool', ['generation_id' => $generationId])->assertJsonPath('result.isError', true);
    expect(RotationRequest::count())->toBe(0);

    Passport::actingAs($this->collaborator, ['mcp:use']);
    callTool('apply-rotation-flags-tool', ['generation_id' => $generationId])->assertJsonPath('result.isError', false);
    callTool('apply-rotation-flags-tool', ['generation_id' => $generationId])->assertJsonPath('result.isError', true);

    expect(RotationRequest::count())->toBe(1);
});

it('denies write tools to a read-only grant before they run', function () {
    mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'sk_live_leaked');
    Passport::actingAs($this->collaborator, ['mcp:read']);

    callTool('propose-rotation-flags-tool', ['reason' => 'Leak', 'app' => $this->billing->slug])
        ->assertOk()
        ->assertJsonPath('result.isError', true)
        ->assertSee('mcp:write');
});

it('lists open rotation requests on visible apps only', function () {
    RotationRequest::factory()->create(['variable_id' => mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'a')->id]);
    RotationRequest::factory()->create(['variable_id' => mcpVariable($this->hidden, $this->hiddenEnv, 'APP_KEY', 'b')->id]);
    Passport::actingAs($this->collaborator, ['mcp:read']);

    $requests = callTool('list-rotation-requests-tool')->assertOk()->json('result.structuredContent.rotation_requests');

    expect(collect($requests)->pluck('key')->all())->toBe(['STRIPE_SECRET']);
});

it('never returns a stored value or echoes a raw secret from any tool', function () {
    $current = mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'sk_live_previous_value', 'sk_live_current_value');
    mcpVariable($this->billing, $this->billingEnv, 'APP_KEY', 'base64:stored_app_key_value');
    Passport::actingAs($this->collaborator, ['mcp:use']);

    $generationId = callTool('propose-rotation-flags-tool', ['reason' => 'Leak', 'app' => $this->billing->slug])
        ->json('result.structuredContent.generation_id');

    $responses = [
        callTool('get-started-tool'),
        callTool('list-apps-tool'),
        callTool('list-variables-tool', ['app' => $this->billing->slug]),
        callTool('match-secret-tool', ['sha256_hashes' => [hash('sha256', 'sk_live_current_value'), hash('sha256', 'sk_live_previous_value')]]),
        callTool('match-secret-tool', ['sha256_hashes' => ['sk_live_raw_secret_sent_by_mistake']]),
        callTool('propose-rotation-flags-tool', ['reason' => 'Leak', 'variable_ids' => [$current->id]]),
        callTool('propose-rotation-flags-tool', ['reason' => 'Leak', 'sha256_hashes' => ['sk_live_raw_secret_sent_by_mistake']]),
        callTool('apply-rotation-flags-tool', ['generation_id' => $generationId]),
        callTool('list-rotation-requests-tool'),
    ];

    foreach ($responses as $response) {
        $response->assertOk();

        expect($response->getContent())
            ->not->toContain('sk_live_current')
            ->not->toContain('sk_live_previous')
            ->not->toContain('stored_app_key')
            ->not->toContain('sk_live_raw')
            ->not->toContain('latest_version');
    }
});

it('queues generated secrets for approval, then generates them without returning them', function () {
    $collaboratorAdmin = User::factory()->create(['role' => UserRole::USER]);
    $this->billing->collaborators()->attach($collaboratorAdmin, ['role' => 'admin']);
    $private = mcpVariable($this->billing, $this->billingEnv, 'PASSPORT_PRIVATE_KEY', 'leaked-private-key');
    $jwt = mcpVariable($this->billing, $this->billingEnv, 'MERCURE_JWT_SECRET', 'leaked-jwt-secret');
    RotationRequest::factory()->create(['variable_id' => $private->id]);
    Passport::actingAs($collaboratorAdmin, ['mcp:use']);

    $proposal = callTool('propose-secret-generation-tool', ['variable_ids' => [$private->id, $jwt->id]])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->json('result.structuredContent');

    expect(collect($proposal['will_generate'])->pluck('keys')->all())
        ->toBe([['PASSPORT_PRIVATE_KEY', 'PASSPORT_PUBLIC_KEY'], ['MERCURE_JWT_SECRET']]);

    $response = callTool('apply-secret-generation-tool', ['generation_id' => $proposal['generation_id']])
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.queued_for_approval.0.keys', ['PASSPORT_PRIVATE_KEY', 'MERCURE_JWT_SECRET']);

    // Nothing changes until someone approves it in the web app.
    expect($private->versions()->count())->toBe(1)
        ->and($jwt->versions()->count())->toBe(1);

    $queued = \App\Models\Proposal::sole();
    expect($queued->source)->toBe('mcp')->and($queued->proposed_by)->toBe($collaboratorAdmin->id);

    auth()->forgetGuards();
    $this->actingAs($collaboratorAdmin, 'web')->post("/proposals/{$queued->id}/approve")->assertRedirect();

    $newPrivate = $private->versions()->latest('id')->first()->value;
    $newJwt = $jwt->versions()->latest('id')->first()->value;

    expect($newJwt)->toMatch('/^[0-9a-f]{64}$/')
        ->and(str_contains($newPrivate, 'PRIVATE KEY'))->toBeTrue()
        ->and($this->billing->variables()->where('key', 'PASSPORT_PUBLIC_KEY')->exists())->toBeTrue()
        ->and($response->getContent())->not->toContain('PRIVATE KEY')
        ->and(RotationRequest::sole()->resolution)->toBe(\App\Enums\RotationResolution::ROTATED)
        ->and($queued->refresh()->status)->toBe('approved');
});

it('refuses to generate keys another service issues, or for people who cannot edit', function () {
    $stripe = mcpVariable($this->billing, $this->billingEnv, 'STRIPE_SECRET', 'sk_live_x');
    $jwt = mcpVariable($this->billing, $this->billingEnv, 'JWT_SECRET', 'old');

    Passport::actingAs($this->owner, ['mcp:use']);
    callTool('propose-secret-generation-tool', ['variable_ids' => [$stripe->id]])
        ->assertJsonPath('result.isError', true)
        ->assertSee('Stripe');

    Passport::actingAs($this->collaborator, ['mcp:use']);
    callTool('propose-secret-generation-tool', ['variable_ids' => [$jwt->id]])
        ->assertJsonPath('result.isError', true)
        ->assertSee('not change its values');

    expect($jwt->versions()->count())->toBe(1);
});

it('only applies a proposal with the tool that made it', function () {
    $jwt = mcpVariable($this->billing, $this->billingEnv, 'JWT_SECRET', 'old');
    Passport::actingAs($this->owner, ['mcp:use']);

    $generationId = callTool('propose-secret-generation-tool', ['variable_ids' => [$jwt->id]])
        ->json('result.structuredContent.generation_id');

    callTool('apply-rotation-flags-tool', ['generation_id' => $generationId])->assertJsonPath('result.isError', true);
    expect(RotationRequest::count())->toBe(0)->and($jwt->versions()->count())->toBe(1);

    callTool('apply-secret-generation-tool', ['generation_id' => $generationId])->assertJsonPath('result.isError', false);
    expect($jwt->versions()->count())->toBe(1)
        ->and(\App\Models\Proposal::sole()->items()->sole()->key)->toBe('JWT_SECRET');
});
