<?php

use App\Models\App;
use App\Models\User;
use App\Enums\UserRole;
use App\Models\LogEntry;
use App\Models\Proposal;
use App\Models\Variable;
use App\Models\ProposalItem;
use Laravel\Passport\Passport;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->owner = User::factory()->create(['role' => UserRole::OWNER]);
    $this->member = User::factory()->create(['role' => UserRole::USER]);
    $this->outsider = User::factory()->create(['role' => UserRole::USER]);

    $this->billing = App::create(['name' => 'Billing']);
    $this->billing->collaborators()->attach($this->member, ['role' => 'user']);
    $this->env = $this->billing->environments()->first();

    $this->billing->variables()->create(['key' => 'DB_PASSWORD', 'environment_id' => $this->env->id])->versions()->create(['value' => 'old-secret']);
});

function proposalUrl(string $suffix): string
{
    return '/api/v2/apps/' . test()->billing->slug . '/environments/' . test()->env->slug . $suffix;
}

function proposalTargetValue(string $key): ?string
{
    return Variable::where('key', $key)->where('environment_id', test()->env->id)->first()?->versions()->latest('id')->first()?->value;
}

/**
 * Proposes changes as the owner through the CLI with a propose-only login.
 */
function proposeAsOwner(array $changes): Proposal
{
    Passport::actingAs(test()->owner, ['cli:read', 'cli:propose']);

    foreach ($changes as $key => $value) {
        test()->putJson(proposalUrl("/variables/{$key}"), ['value' => $value, 'create' => true])->assertAccepted();
    }

    auth()->forgetGuards();
    auth()->shouldUse('web');

    return Proposal::latest('id')->firstOrFail();
}

test('a propose-only login queues changes instead of applying them', function () {
    Passport::actingAs($this->owner, ['cli:read', 'cli:propose']);

    $this->putJson(proposalUrl('/variables/DB_PASSWORD'), ['value' => 'new-secret'])
        ->assertAccepted()
        ->assertJsonPath('queued', true)
        ->assertJsonPath('proposal.changes', 1);
    $this->putJson(proposalUrl('/variables/NEW_FLAG'), ['value' => 'true', 'create' => true])
        ->assertAccepted()
        ->assertJsonPath('proposal.changes', 2);

    expect(proposalTargetValue('DB_PASSWORD'))->toBe('old-secret')
        ->and(proposalTargetValue('NEW_FLAG'))->toBeNull()
        ->and(Proposal::sole()->items()->pluck('action', 'key')->all())->toBe(['DB_PASSWORD' => 'set', 'NEW_FLAG' => 'create']);
});

test('environments that need approval queue even direct changes', function () {
    $this->env->environmentType->update(['requires_approval' => true]);
    Passport::actingAs($this->owner, ['cli:read', 'cli:write']);

    $this->putJson(proposalUrl('/variables/DB_PASSWORD'), ['value' => 'new'])->assertAccepted();
    expect(proposalTargetValue('DB_PASSWORD'))->toBe('old-secret');

    $this->env->environmentType->update(['requires_approval' => false]);
    $this->putJson(proposalUrl('/variables/DB_PASSWORD'), ['value' => 'new'])->assertOk();
    expect(proposalTargetValue('DB_PASSWORD'))->toBe('new');
});

test('approving applies the changes as the proposer and keeps the history', function () {
    $proposal = proposeAsOwner(['DB_PASSWORD' => 'new-secret', 'NEW_FLAG' => 'true']);

    $this->actingAs($this->owner)->post("/proposals/{$proposal->id}/approve", ['note' => 'looks good'])->assertRedirect();

    expect(proposalTargetValue('DB_PASSWORD'))->toBe('new-secret')
        ->and(proposalTargetValue('NEW_FLAG'))->toBe('true')
        ->and(Variable::where('key', 'DB_PASSWORD')->first()->versions()->latest('id')->first()->user_id)->toBe($this->owner->id);

    $proposal->refresh();
    expect($proposal->status)->toBe(Proposal::APPROVED)
        ->and($proposal->reviewed_by)->toBe($this->owner->id)
        ->and($proposal->review_note)->toBe('looks good')
        ->and($proposal->items()->pluck('status')->unique()->all())->toBe([ProposalItem::APPLIED])
        ->and($proposal->items()->whereNotNull('value')->count())->toBe(0)
        ->and(LogEntry::where('action', 'proposal_approved')->exists())->toBeTrue();
});

test('approving some changes rejects the rest', function () {
    $proposal = proposeAsOwner(['DB_PASSWORD' => 'new-secret', 'NEW_FLAG' => 'true']);
    $keep = $proposal->items()->where('key', 'NEW_FLAG')->value('id');

    $this->actingAs($this->owner)->post("/proposals/{$proposal->id}/approve", ['item_ids' => [$keep]]);

    expect(proposalTargetValue('NEW_FLAG'))->toBe('true')
        ->and(proposalTargetValue('DB_PASSWORD'))->toBe('old-secret')
        ->and($proposal->refresh()->status)->toBe(Proposal::PARTIALLY_APPROVED)
        ->and($proposal->items()->where('key', 'DB_PASSWORD')->value('status'))->toBe(ProposalItem::REJECTED);
});

test('a change to a variable edited since it was proposed is skipped', function () {
    $proposal = proposeAsOwner(['DB_PASSWORD' => 'from-agent']);
    Variable::where('key', 'DB_PASSWORD')->first()->versions()->create(['value' => 'edited-by-a-person']);

    $this->actingAs($this->owner)->get('/proposals')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('groups.0.proposals.0.items.0.stale', true));

    $this->actingAs($this->owner)->post("/proposals/{$proposal->id}/approve");

    expect(proposalTargetValue('DB_PASSWORD'))->toBe('edited-by-a-person')
        ->and($proposal->items()->sole()->status)->toBe(ProposalItem::CONFLICT)
        ->and($proposal->refresh()->status)->toBe(Proposal::REJECTED);
});

test('rejecting applies nothing and erases the proposed values', function () {
    $proposal = proposeAsOwner(['DB_PASSWORD' => 'from-agent']);

    $this->actingAs($this->owner)->post("/proposals/{$proposal->id}/reject", ['note' => 'no']);

    expect(proposalTargetValue('DB_PASSWORD'))->toBe('old-secret')
        ->and($proposal->refresh()->status)->toBe(Proposal::REJECTED)
        ->and($proposal->items()->sole()->value)->toBeNull();

    $this->actingAs($this->owner)->post("/proposals/{$proposal->id}/approve")->assertStatus(409);
});

test('only people who could make the change can approve it', function () {
    $proposal = proposeAsOwner(['DB_PASSWORD' => 'from-agent']);

    $this->actingAs($this->member)->post("/proposals/{$proposal->id}/approve")->assertForbidden();
    $this->actingAs($this->outsider)->post("/proposals/{$proposal->id}/approve")->assertForbidden();

    expect(proposalTargetValue('DB_PASSWORD'))->toBe('old-secret');
});

test('reviewers can compare values while a change is pending', function () {
    $proposal = proposeAsOwner(['DB_PASSWORD' => 'from-agent']);
    $item = $proposal->items()->sole();
    $url = "/proposals/{$proposal->id}/items/{$item->id}/values";

    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJson(['current' => 'old-secret', 'proposed' => 'from-agent']);
    $this->actingAs($this->outsider)->getJson($url)->assertForbidden();

    $this->actingAs($this->owner)->post("/proposals/{$proposal->id}/approve");
    $this->actingAs($this->owner)->getJson($url)->assertStatus(410);
});

test('generated values are only created when the proposal is approved', function () {
    Passport::actingAs($this->owner, ['cli:read', 'cli:propose']);
    $this->postJson(proposalUrl('/generate'), ['keys' => ['APP_KEY'], 'create' => true])->assertAccepted();
    expect(proposalTargetValue('APP_KEY'))->toBeNull()
        ->and(ProposalItem::sole()->value)->toBeNull();

    auth()->forgetGuards();
    auth()->shouldUse('web');
    $this->actingAs($this->owner)->post('/proposals/' . Proposal::sole()->id . '/approve');

    expect(proposalTargetValue('APP_KEY'))->toStartWith('base64:');
});

test('the page groups proposals by app and environment, without values', function () {
    proposeAsOwner(['DB_PASSWORD' => 'from-agent']);

    $this->actingAs($this->member)->get('/proposals')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('proposals/index')
            ->where('groups.0.app.name', 'Billing')
            ->where('groups.0.pending', 1)
            ->where('groups.0.proposals.0.can_review', false)
            ->where('groups.0.proposals.0.items.0.key', 'DB_PASSWORD'));

    expect($this->actingAs($this->owner)->get('/proposals')->getContent())->not->toContain('from-agent');
    $this->actingAs($this->outsider)->get('/proposals')->assertInertia(fn (AssertableInertia $page) => $page->where('groups', []));
});

test('expired proposals cannot be approved and new changes start a new one', function () {
    $proposal = proposeAsOwner(['DB_PASSWORD' => 'from-agent']);
    $proposal->update(['expires_at' => now()->subMinute()]);

    $this->actingAs($this->owner)->post("/proposals/{$proposal->id}/approve")->assertStatus(409);

    $next = proposeAsOwner(['DB_PASSWORD' => 'again']);
    expect($next->id)->not->toBe($proposal->id);
});

test('the CLI can list proposals and follow one, without values', function () {
    $proposal = proposeAsOwner(['DB_PASSWORD' => 'from-agent']);
    Passport::actingAs($this->owner, ['cli:read']);

    $this->getJson('/api/v2/proposals?pending=1&app=' . $this->billing->slug)
        ->assertOk()
        ->assertJsonPath('proposals.0.id', $proposal->id)
        ->assertJsonPath('proposals.0.changes.0.key', 'DB_PASSWORD')
        ->assertDontSee('from-agent');

    $this->getJson("/api/v2/proposals/{$proposal->id}")->assertJsonPath('proposal.status', 'pending');

    Passport::actingAs($this->outsider, ['cli:read']);
    $this->getJson("/api/v2/proposals/{$proposal->id}")->assertForbidden();
    $this->getJson('/api/v2/proposals')->assertJsonPath('proposals', []);
});
