<?php

use App\Models\App;
use App\Models\VariableVersion;
use App\Support\Rotation\SecretFingerprint;

test('the command fingerprints versions saved before fingerprints existed', function () {
    $app = App::create(['name' => 'Legacy']);
    $variable = $app->variables()->create(['key' => 'APP_KEY', 'environment_id' => $app->environments()->value('environments.id')]);
    $version = $variable->versions()->create(['value' => 'base64:legacy']);
    VariableVersion::whereKey($version->id)->update(['fingerprint' => null]);

    $this->artisan('envault:fingerprint-versions')->assertSuccessful();

    expect($version->fresh()->fingerprint)->toBe(app(SecretFingerprint::class)->forDigest(hash('sha256', 'base64:legacy')));
});
