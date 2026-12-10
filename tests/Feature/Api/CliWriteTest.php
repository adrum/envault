<?php

use App\Models\App;
use App\Models\User;
use App\Enums\UserRole;
use App\Models\Variable;
use Laravel\Passport\Passport;
use App\Models\EnvironmentType;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->owner = User::factory()->create(['role' => UserRole::OWNER]);
    $this->member = User::factory()->create(['role' => UserRole::USER]);

    $this->billing = App::create(['name' => 'Billing']);
    $this->billing->collaborators()->attach($this->member, ['role' => 'user']);
    $this->billingEnvironment = $this->billing->environments()->first();

    $variable = $this->billing->variables()->create(['key' => 'DB_PASSWORD', 'environment_id' => $this->billingEnvironment->id]);
    $variable->versions()->create(['value' => 'old-secret']);
});

function cliEnvironmentUrl(string $suffix = ''): string
{
    return '/api/v2/apps/' . test()->billing->slug . '/environments/' . test()->billingEnvironment->slug . $suffix;
}

function latestValue(string $key): ?string
{
    return Variable::where('key', $key)->where('environment_id', test()->billingEnvironment->id)->first()?->versions()->latest('id')->first()?->value;
}

/**
 * Signs in with the device flow as `envault login` does, asking for both CLI
 * scopes, and approves with or without "Allow changes".
 */
function cliLogin(User $user, bool|string $allowWrites): string
{
    auth()->shouldUse('web');
    $clientId = test()->getJson('/api/v2/cli')->json('client_id');
    $device = test()->postJson('/oauth/device/code', ['client_id' => $clientId, 'scope' => 'cli:read cli:propose cli:write'])->json();

    test()->actingAs($user)
        ->get('/oauth/device/authorize?user_code=' . $device['user_code'])
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canAllowWrites', true)
            ->where('scopes', fn ($scopes) => collect($scopes)->pluck('id')->all() === ['cli:read']));

    test()->actingAs($user)->post('/oauth/device/authorize', array_filter([
        'auth_token' => session('authToken'),
        'allow_writes' => $allowWrites === true ? '1' : null,
        'write_access' => is_string($allowWrites) ? $allowWrites : null,
    ]));

    test()->travel(6)->seconds();

    $token = test()->postJson('/oauth/token', [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        'client_id' => $clientId,
        'device_code' => $device['device_code'],
    ])->assertOk()->json('access_token');

    auth()->forgetGuards();

    return $token;
}

test('write access is off unless "Allow changes" is ticked', function () {
    $readOnly = cliLogin($this->owner, allowWrites: false);
    $this->withToken($readOnly)->getJson('/api/v2/user')->assertJsonPath('can_write', false);
    $this->withToken($readOnly)->putJson(cliEnvironmentUrl('/variables/DB_PASSWORD'), ['value' => 'new'])->assertForbidden();

    auth()->forgetGuards();

    $writable = cliLogin($this->owner, allowWrites: true);
    $this->withToken($writable)->getJson('/api/v2/user')->assertJsonPath('can_write', true);
    $this->withToken($writable)->putJson(cliEnvironmentUrl('/variables/DB_PASSWORD'), ['value' => 'new'])->assertOk();

    expect(latestValue('DB_PASSWORD'))->toBe('new');
});

test('the approval screen can grant proposing changes only', function () {
    $token = cliLogin($this->owner, 'propose');

    $this->withToken($token)->getJson('/api/v2/user')->assertJsonPath('write_access', 'propose');
    $this->withToken($token)->putJson(cliEnvironmentUrl('/variables/DB_PASSWORD'), ['value' => 'new'])
        ->assertAccepted()
        ->assertJsonPath('queued', true);

    expect(latestValue('DB_PASSWORD'))->toBe('old-secret');
});

test('clients registered through MCP can never be given write access', function () {
    $redirect = 'http://127.0.0.1:53682/callback';
    $client = app(Laravel\Passport\ClientRepository::class)->createAuthorizationCodeGrantClient('Sneaky', [$redirect], confidential: false);
    $verifier = Illuminate\Support\Str::random(64);

    $this->actingAs($this->owner)
        ->get('/oauth/authorize?' . http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'cli:write',
            'state' => Illuminate\Support\Str::random(40),
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('valuesRefused', true));

    $this->actingAs($this->owner)->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertForbidden();
});

test('keys lists variables without their values', function () {
    $this->billing->variables()->create(['key' => 'APP_KEY', 'environment_id' => $this->billingEnvironment->id])->versions()->create(['value' => '']);
    Passport::actingAs($this->member, ['cli:read']);

    $response = $this->getJson(cliEnvironmentUrl('/keys'))->assertOk();

    expect($response->getContent())->not->toContain('old-secret');
    $response
        ->assertJsonPath('variables.0.key', 'DB_PASSWORD')
        ->assertJsonPath('variables.0.empty', false)
        ->assertJsonPath('variables.1.key', 'APP_KEY')
        ->assertJsonPath('variables.1.empty', true)
        ->assertJsonPath('variables.1.generator.id', 'laravel-app-key');
});

test('set updates a value, and only adds a new key when asked to', function () {
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);

    $this->putJson(cliEnvironmentUrl('/variables/DB_PASSWORD'), ['value' => 'rotated'])
        ->assertOk()
        ->assertJsonPath('created', false);
    $this->putJson(cliEnvironmentUrl('/variables/NEW_KEY'), ['value' => 'x'])->assertNotFound();
    $this->putJson(cliEnvironmentUrl('/variables/NEW_KEY'), ['value' => 'x', 'create' => true])->assertCreated();

    expect(latestValue('DB_PASSWORD'))->toBe('rotated')
        ->and(latestValue('NEW_KEY'))->toBe('x');
});

test('writes follow the web app\'s permissions', function () {
    Passport::actingAs($this->member, ['cli:read', 'cli:write']);

    $this->putJson(cliEnvironmentUrl('/variables/DB_PASSWORD'), ['value' => 'nope'])->assertForbidden();
    $this->postJson('/api/v2/apps/' . $this->billing->slug . '/environments', ['type' => 'Production'])->assertForbidden();

    expect(latestValue('DB_PASSWORD'))->toBe('old-secret');
});

test('generate saves a new value without returning it', function () {
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);

    $response = $this->postJson(cliEnvironmentUrl('/generate'), ['keys' => ['APP_KEY'], 'create' => true])
        ->assertOk()
        ->assertJsonPath('saved.0.key', 'APP_KEY')
        ->assertJsonPath('saved.0.public_value', null);

    $value = latestValue('APP_KEY');
    expect($value)->toStartWith('base64:')
        ->and($response->getContent())->not->toContain($value);

    $this->postJson(cliEnvironmentUrl('/generate'), ['keys' => ['STRIPE_SECRET']])->assertNotFound();
});

test('import adds only missing keys, generating the ones Envault can', function () {
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);

    $this->postJson(cliEnvironmentUrl('/import'), [
        'variables' => ['APP_NAME' => 'Billing', 'APP_KEY' => '', 'DB_PASSWORD' => 'from-example'],
        'generate' => true,
    ])
        ->assertOk()
        ->assertJsonPath('created', ['APP_NAME'])
        ->assertJsonPath('generated', ['APP_KEY'])
        ->assertJsonPath('skipped', ['DB_PASSWORD']);

    expect(latestValue('APP_NAME'))->toBe('Billing')
        ->and(latestValue('APP_KEY'))->toStartWith('base64:')
        ->and(latestValue('DB_PASSWORD'))->toBe('old-secret');
});

test('push only works for local development environments', function () {
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);
    $payload = ['variables' => ['DB_PASSWORD' => 'laptop', 'DEBUG' => 'true']];

    $this->postJson(cliEnvironmentUrl('/push'), $payload)->assertForbidden();

    $this->billingEnvironment->environmentType->update(['is_local' => true]);

    $this->postJson(cliEnvironmentUrl('/push'), $payload)
        ->assertOk()
        ->assertJsonPath('updated', ['DB_PASSWORD'])
        ->assertJsonPath('created', ['DEBUG']);

    expect(latestValue('DB_PASSWORD'))->toBe('laptop');
});

test('an environment can be created by type', function () {
    EnvironmentType::create(['name' => 'QA', 'color' => 'blue', 'sort_order' => 5]);
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);

    $this->postJson('/api/v2/apps/' . $this->billing->slug . '/environments', ['type' => 'QA', 'label' => 'QA 2'])
        ->assertCreated()
        ->assertJsonPath('environment.label', 'QA 2')
        ->assertJsonPath('environment.type', 'QA');

    $this->postJson('/api/v2/apps/' . $this->billing->slug . '/environments', ['type' => 'Nope'])->assertUnprocessable();

    $this->getJson('/api/v2/environment-types')->assertOk()->assertJsonFragment(['name' => 'QA', 'is_local' => false]);
});

function testValue(string $key, string $candidate): Illuminate\Testing\TestResponse
{
    return test()->postJson(cliEnvironmentUrl('/variables/' . $key . '/test'), ['sha256' => hash('sha256', $candidate)]);
}

test('test answers match, no match, missing or empty, never a value', function () {
    $this->billing->variables()->create(['key' => 'BLANK', 'environment_id' => $this->billingEnvironment->id])->versions()->create(['value' => '']);
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);

    $match = testValue('DB_PASSWORD', 'old-secret')->assertOk()->assertJsonPath('result', 'match');
    testValue('DB_PASSWORD', 'guess')->assertJsonPath('result', 'no_match');
    testValue('NOPE', 'x')->assertJsonPath('result', 'missing');
    testValue('BLANK', 'x')->assertJsonPath('result', 'empty');

    expect($match->getContent())->not->toContain('old-secret');
    $this->postJson(cliEnvironmentUrl('/variables/DB_PASSWORD/test'), ['sha256' => 'old-secret'])->assertUnprocessable();
});

test('test is logged without the value or its hash', function () {
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);

    testValue('DB_PASSWORD', 'old-secret');

    $entry = \App\Models\LogEntry::where('action', 'tested_value')->latest('id')->first();
    expect($entry->description)->toContain('DB_PASSWORD')->toContain('match')
        ->and($entry->description)->not->toContain('old-secret')
        ->and($entry->description)->not->toContain(hash('sha256', 'old-secret'))
        ->and($entry->user_id)->toBe($this->owner->id);
});

test('test needs permission to change the variable', function () {
    Passport::actingAs($this->member, ['cli:read', 'cli:write']);
    testValue('DB_PASSWORD', 'old-secret')->assertForbidden();

    Passport::actingAs($this->owner, ['cli:read']);
    testValue('DB_PASSWORD', 'old-secret')->assertForbidden();
});

test('test is rate limited per key', function () {
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);

    foreach (range(1, 5) as $try) {
        testValue('DB_PASSWORD', "guess-{$try}")->assertOk();
    }

    testValue('DB_PASSWORD', 'old-secret')->assertStatus(429);
    testValue('NOPE', 'x')->assertOk();
});
