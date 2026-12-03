<?php

use App\Models\App;
use App\Models\User;
use App\Enums\UserRole;
use App\Models\AppSetupToken;
use App\Models\EnvironmentType;

beforeEach(function () {
    $this->owner = User::factory()->create(['role' => UserRole::OWNER]);
    $this->vault = App::create(['name' => 'Billing']);
    $this->local = $this->vault->environments()->first();
    $productionType = EnvironmentType::firstOrCreate(['name' => 'Production'], ['color' => 'red', 'sort_order' => 1]);
    $this->production = $this->vault->environments()->create(['label' => 'Production', 'environment_type_id' => $productionType->id]);

    foreach ([[$this->local, 'local-db'], [$this->production, 'prod-db']] as [$environment, $value]) {
        $variable = $this->vault->variables()->create(['key' => 'DB_PASSWORD', 'environment_id' => $environment->id]);
        $variable->versions()->create(['value' => $value]);
    }
});

function setupFor(App $app, ?int $environmentId, User $user): array
{
    AppSetupToken::create(['app_id' => $app->id, 'token' => $token = 'setup-' . uniqid(), 'environment_id' => $environmentId, 'user_id' => $user->id]);

    return test()->postJson("/api/v1/apps/{$app->id}/setup/{$token}")->assertOk()->json();
}

function pullValues(App $app, string $authToken, array $query = []): array
{
    $response = test()->withToken($authToken)
        ->postJson("/api/v1/apps/{$app->id}/update" . ($query ? '?' . http_build_query($query) : ''))
        ->assertOk();

    return collect($response->json('variables'))->map(fn ($variable) => $variable['latest_version']['value'])->all();
}

test('setup returns only the variables of the environment the token was issued for', function () {
    $setup = setupFor($this->vault, $this->production->id, $this->owner);

    expect(collect($setup['app']['variables'])->pluck('latest_version.value')->all())->toBe(['prod-db'])
        ->and($setup['environment']['id'])->toBe($this->production->id);
});

test('later pulls stay on the environment chosen at setup', function () {
    $setup = setupFor($this->vault, $this->production->id, $this->owner);

    expect(pullValues($this->vault, $setup['authToken']))->toBe(['prod-db']);
});

test('a pull can name the environment explicitly by slug or id', function () {
    $setup = setupFor($this->vault, $this->production->id, $this->owner);

    expect(pullValues($this->vault, $setup['authToken'], ['environment' => $this->local->slug]))->toBe(['local-db'])
        ->and(pullValues($this->vault, $setup['authToken'], ['environment' => (string) $this->production->id]))->toBe(['prod-db']);
});

test('naming an environment of another app is refused', function () {
    $setup = setupFor($this->vault, $this->production->id, $this->owner);
    $other = App::create(['name' => 'Other']);

    $this->withToken($setup['authToken'])
        ->postJson("/api/v1/apps/{$this->vault->id}/update?environment=" . $other->environments()->value('id'))
        ->assertNotFound();
});

test('tokens issued before environments were recorded pull the default environment', function () {
    $legacyToken = $this->owner->createToken('legacy')->plainTextToken;

    expect(pullValues($this->vault, $legacyToken))->toBe(['local-db']);
});
