<?php

use App\Models\App;
use App\Models\User;
use App\Enums\UserRole;
use App\Models\LogEntry;
use App\Models\Variable;
use App\Models\RotationRequest;
use App\Jobs\DispatchWebhookJob;
use App\Enums\RotationResolution;
use Illuminate\Support\Facades\Queue;
use App\Support\Webhooks\WebhookEvents;
use App\Support\Rotation\SecretFingerprint;

beforeEach(function () {
    Queue::fake();

    $this->owner = User::factory()->create(['role' => UserRole::OWNER]);
    $this->collaborator = User::factory()->create(['role' => UserRole::USER]);
    $this->outsider = User::factory()->create(['role' => UserRole::USER]);

    $this->vault = App::create(['name' => 'Billing']);
    $this->vault->collaborators()->attach($this->collaborator, ['role' => 'user']);
    $this->environmentId = $this->vault->environments()->value('environments.id');
});

function makeVariable(App $app, int $environmentId, string $key, string $value): Variable
{
    $variable = $app->variables()->create(['key' => $key, 'environment_id' => $environmentId]);
    $variable->versions()->create(['value' => $value]);

    return $variable;
}

test('a read-only collaborator can flag a variable and the flag is audited', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');

    $this->actingAs($this->collaborator)
        ->post(route('rotations.store-variable', $variable), ['reason' => 'Found in git history'])
        ->assertSessionHasNoErrors();

    $request = RotationRequest::sole();
    expect($request->variable_id)->toBe($variable->id)
        ->and($request->requested_by)->toBe($this->collaborator->id)
        ->and($request->isOpen())->toBeTrue()
        ->and(LogEntry::where('action', 'rotation_requested')->count())->toBe(1);
});

test('a user outside the app cannot flag its variables', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');

    $this->actingAs($this->outsider)
        ->post(route('rotations.store-variable', $variable), ['reason' => 'Found in git history'])
        ->assertForbidden();

    expect(RotationRequest::count())->toBe(0);
});

test('a reason is required to flag a variable', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');

    $this->actingAs($this->owner)
        ->post(route('rotations.store-variable', $variable), ['reason' => ''])
        ->assertSessionHasErrors('reason');
});

test('flagging an already flagged variable does not open a second request', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');

    $this->actingAs($this->owner)->post(route('rotations.store-variable', $variable), ['reason' => 'first']);
    $this->actingAs($this->owner)->post(route('rotations.store-variable', $variable), ['reason' => 'second']);

    expect(RotationRequest::count())->toBe(1);
});

test('flagging an environment without a selection flags only secret-looking keys', function () {
    makeVariable($this->vault, $this->environmentId, 'APP_NAME', 'Billing');
    makeVariable($this->vault, $this->environmentId, 'APP_KEY', 'base64:abc');
    makeVariable($this->vault, $this->environmentId, 'DB_PASSWORD', 'hunter2');
    makeVariable($this->vault, $this->environmentId, 'VITE_REVERB_APP_KEY', 'public');
    makeVariable($this->vault, $this->environmentId, 'STRIPE_KEY', 'pk_live_publishable');
    makeVariable($this->vault, $this->environmentId, 'STRIPE_PUBLISHABLE_KEY', 'pk_live_publishable');

    $this->actingAs($this->collaborator)
        ->post(route('rotations.store-app', $this->vault), [
            'reason' => 'Environment leaked',
            'environment_id' => $this->environmentId,
        ])
        ->assertSessionHasNoErrors();

    $flaggedKeys = RotationRequest::with('variable')->get()->pluck('variable.key')->sort()->values()->all();
    expect($flaggedKeys)->toBe(['APP_KEY', 'DB_PASSWORD'])
        ->and(RotationRequest::distinct()->count('batch_id'))->toBe(1);
});

test('an explicit selection ignores variables from other apps', function () {
    $mine = makeVariable($this->vault, $this->environmentId, 'APP_NAME', 'Billing');
    $other = App::create(['name' => 'Other']);
    $theirs = makeVariable($other, $other->environments()->value('environments.id'), 'APP_KEY', 'x');

    $this->actingAs($this->owner)
        ->post(route('rotations.store-app', $this->vault), [
            'reason' => 'Leak',
            'variable_ids' => [$mine->id, $theirs->id],
        ])
        ->assertSessionHasNoErrors();

    expect(RotationRequest::pluck('variable_id')->all())->toBe([$mine->id]);
});

test('saving a new value resolves the open request as rotated', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');
    $this->actingAs($this->owner)->post(route('rotations.store-variable', $variable), ['reason' => 'Leak']);

    $this->actingAs($this->owner)
        ->patch(route('variables.update', $variable), ['value' => 'sk_live_fresh'])
        ->assertSessionHasNoErrors();

    $request = RotationRequest::sole();
    expect($request->resolution)->toBe(RotationResolution::ROTATED)
        ->and($request->resolved_by)->toBe($this->owner->id);
});

test('saving the flagged value again leaves the request open', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');
    $this->actingAs($this->owner)->post(route('rotations.store-variable', $variable), ['reason' => 'Leak']);

    $this->actingAs($this->owner)->patch(route('variables.update', $variable), ['value' => 'sk_live_leaked']);

    expect(RotationRequest::sole()->isOpen())->toBeTrue();
});

test('rolling back to the flagged value leaves the request open', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_old');
    $variable->versions()->create(['value' => 'sk_live_leaked']);
    $leakedVersion = $variable->versions()->latest('id')->first();
    $this->actingAs($this->owner)->post(route('rotations.store-variable', $variable), ['reason' => 'Leak']);

    $this->actingAs($this->owner)->post(route('variables.rollback', $variable), ['version_id' => $leakedVersion->id]);
    expect(RotationRequest::sole()->isOpen())->toBeTrue();
});

test('an app admin can dismiss a flag but a read-only collaborator cannot', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');
    $request = RotationRequest::factory()->create(['variable_id' => $variable->id]);

    $this->actingAs($this->collaborator)
        ->post(route('rotations.dismiss', $request), ['note' => 'test key'])
        ->assertForbidden();
    expect($request->fresh()->isOpen())->toBeTrue();

    $appAdmin = User::factory()->create(['role' => UserRole::USER]);
    $this->vault->collaborators()->attach($appAdmin, ['role' => 'admin']);

    $this->actingAs($appAdmin)
        ->post(route('rotations.dismiss', $request), ['note' => 'test key'])
        ->assertSessionHasNoErrors();

    expect($request->fresh()->resolution)->toBe(RotationResolution::DISMISSED)
        ->and($request->fresh()->resolution_note)->toBe('test key');
});

test('the rotations page lists only requests on apps the user can see', function () {
    $mine = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'a');
    $other = App::create(['name' => 'Other']);
    $theirs = makeVariable($other, $other->environments()->value('environments.id'), 'APP_KEY', 'b');
    RotationRequest::factory()->create(['variable_id' => $mine->id]);
    RotationRequest::factory()->create(['variable_id' => $theirs->id]);

    $this->actingAs($this->collaborator)
        ->get(route('rotations.index'))
        ->assertInertia(fn ($page) => $page
            ->component('rotations/index', false)
            ->has('requests', 1)
            ->where('requests.0.variable.key', 'STRIPE_SECRET'));
});

test('rotation webhook payloads never include secret values', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');
    $webhook = \App\Models\Webhook::create([
        'name' => 'hook', 'url' => 'https://example.com/hook', 'secret' => 'x',
        'events' => [WebhookEvents::ROTATION_REQUESTED], 'active' => true, 'all_apps' => true,
    ]);

    $this->actingAs($this->owner)->post(route('rotations.store-variable', $variable), ['reason' => 'Leak']);

    Queue::assertPushed(DispatchWebhookJob::class, function (DispatchWebhookJob $job) {
        $json = json_encode($job->payload);

        return $job->event === WebhookEvents::ROTATION_REQUESTED
            && str_contains($json, 'STRIPE_SECRET')
            && !str_contains($json, 'sk_live_leaked');
    });
});

test('rotating saves the new value and resolves the flag', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');
    $request = RotationRequest::factory()->create([
        'variable_id' => $variable->id,
        'flagged_fingerprint' => app(SecretFingerprint::class)->forValue('sk_live_leaked'),
    ]);

    $this->actingAs($this->owner)
        ->post(route('rotations.rotate', $request), ['value' => 'sk_live_fresh'])
        ->assertSessionHasNoErrors();

    expect($variable->versions()->latest('id')->first()->value)->toBe('sk_live_fresh')
        ->and($request->fresh()->resolution)->toBe(RotationResolution::ROTATED)
        ->and(LogEntry::where('action', 'updated_value')->count())->toBe(1);
});

test('rotating refuses the value that was exposed', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');
    $request = RotationRequest::factory()->create([
        'variable_id' => $variable->id,
        'flagged_fingerprint' => app(SecretFingerprint::class)->forValue('sk_live_leaked'),
    ]);

    $this->actingAs($this->owner)
        ->post(route('rotations.rotate', $request), ['value' => 'sk_live_leaked'])
        ->assertSessionHasErrors('value');

    expect($variable->versions()->count())->toBe(1)
        ->and($request->fresh()->isOpen())->toBeTrue();
});

test('a read-only collaborator can see a flag but cannot rotate it', function () {
    $variable = makeVariable($this->vault, $this->environmentId, 'STRIPE_SECRET', 'sk_live_leaked');
    $request = RotationRequest::factory()->create(['variable_id' => $variable->id]);

    $this->actingAs($this->collaborator)
        ->get(route('rotations.index'))
        ->assertInertia(fn ($page) => $page->component('rotations/index', false)->where('requests.0.can_rotate', false));

    $this->actingAs($this->collaborator)
        ->post(route('rotations.rotate', $request), ['value' => 'sk_live_fresh'])
        ->assertForbidden();

    expect($variable->versions()->count())->toBe(1);
});
