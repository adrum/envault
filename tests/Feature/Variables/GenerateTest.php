<?php

use App\Models\App;
use App\Models\User;
use App\Enums\UserRole;
use App\Models\Variable;
use App\Models\RotationRequest;
use App\Enums\RotationResolution;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();

    $this->owner = User::factory()->create(['role' => UserRole::OWNER]);
    $this->collaborator = User::factory()->create(['role' => UserRole::USER]);

    $this->vault = App::create(['name' => 'Billing']);
    $this->vault->collaborators()->attach($this->collaborator, ['role' => 'user']);
    $this->environmentId = $this->vault->environments()->value('environments.id');
});

function generatorVariable(App $app, int $environmentId, string $key, string $value): Variable
{
    $variable = $app->variables()->create(['key' => $key, 'environment_id' => $environmentId]);
    $variable->versions()->create(['value' => $value]);

    return $variable;
}

function currentValue(App $app, string $key): ?string
{
    return $app->variables()->where('key', $key)->first()?->versions()->latest('id')->first()?->value;
}

test('generating a value returns it for the form without saving', function () {
    $variable = generatorVariable($this->vault, $this->environmentId, 'JWT_SECRET', 'old');

    $value = $this->actingAs($this->owner)
        ->postJson(route('variables.generate', $variable))
        ->assertOk()
        ->json('value');

    expect($value)->toMatch('/^[0-9a-f]{64}$/')
        ->and($variable->versions()->count())->toBe(1);
});

test('values issued elsewhere and ones that must save directly are not returned to the form', function (string $key) {
    $variable = generatorVariable($this->vault, $this->environmentId, $key, 'old');

    $this->actingAs($this->owner)
        ->postJson(route('variables.generate', $variable))
        ->assertStatus(422);
})->with(['STRIPE_SECRET', 'APP_KEY', 'PASSPORT_PRIVATE_KEY']);

test('generating a Passport key pair saves both keys and resolves an open flag', function () {
    $private = generatorVariable($this->vault, $this->environmentId, 'PASSPORT_PRIVATE_KEY', 'leaked');
    $request = RotationRequest::factory()->create(['variable_id' => $private->id]);

    $this->actingAs($this->owner)
        ->post(route('variables.generate-and-save', $private))
        ->assertSessionHasNoErrors();

    $privateKey = currentValue($this->vault, 'PASSPORT_PRIVATE_KEY');
    $publicKey = currentValue($this->vault, 'PASSPORT_PUBLIC_KEY');

    openssl_sign('envault', $signature, $privateKey, OPENSSL_ALGO_SHA256);

    expect(openssl_verify('envault', $signature, $publicKey, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and($request->fresh()->resolution)->toBe(RotationResolution::ROTATED)
        ->and($this->vault->variables()->where('key', 'PASSPORT_PUBLIC_KEY')->value('environment_id'))->toBe($this->environmentId);
});

test('replacing APP_KEY keeps the outgoing key in APP_PREVIOUS_KEYS', function () {
    $appKey = generatorVariable($this->vault, $this->environmentId, 'APP_KEY', 'base64:outgoing');
    generatorVariable($this->vault, $this->environmentId, 'APP_PREVIOUS_KEYS', 'base64:older');

    $this->actingAs($this->owner)->post(route('variables.generate-and-save', $appKey))->assertSessionHasNoErrors();

    expect(currentValue($this->vault, 'APP_KEY'))->toStartWith('base64:')->not->toBe('base64:outgoing')
        ->and(currentValue($this->vault, 'APP_PREVIOUS_KEYS'))->toBe('base64:outgoing,base64:older');
});

test('replacing APP_KEY creates APP_PREVIOUS_KEYS when it does not exist yet', function () {
    $appKey = generatorVariable($this->vault, $this->environmentId, 'APP_KEY', 'base64:outgoing');

    $this->actingAs($this->owner)->post(route('variables.generate-and-save', $appKey))->assertSessionHasNoErrors();

    expect(currentValue($this->vault, 'APP_PREVIOUS_KEYS'))->toBe('base64:outgoing');
});

test('a read-only collaborator cannot generate values', function () {
    $variable = generatorVariable($this->vault, $this->environmentId, 'JWT_SECRET', 'old');

    $this->actingAs($this->collaborator)->postJson(route('variables.generate', $variable))->assertForbidden();
    $this->actingAs($this->collaborator)->post(route('variables.generate-and-save', $variable))->assertForbidden();

    expect($variable->versions()->count())->toBe(1);
});

test('the app page describes each variable generator without values', function () {
    generatorVariable($this->vault, $this->environmentId, 'PASSPORT_PRIVATE_KEY', 'secret-pem');

    $this->actingAs($this->owner)
        ->get(route('apps.show', $this->vault))
        ->assertInertia(fn ($page) => $page
            ->where('app.environments.0.variables.0.generator.id', 'passport-keys')
            ->where('app.environments.0.variables.0.generator.saves_directly', true));
});
