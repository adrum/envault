<?php

namespace Database\Seeders;

use App\Models\App;
use App\Models\User;
use App\Models\Variable;
use App\Enums\RotationSource;
use App\Models\EnvironmentType;
use App\Models\RotationRequest;
use Illuminate\Database\Seeder;
use App\Enums\RotationResolution;

/**
 * Demo data for rotation flags: two apps with production and staging
 * environments, a few open flags (from the web and from the MCP server) and
 * one already rotated. Safe to run more than once: it only adds what is missing.
 *
 * php artisan db:seed --class=RotationDemoSeeder
 */
class RotationDemoSeeder extends Seeder
{
    public function run(): void
    {
        $owner = User::where('role', 'owner')->orderBy('id')->first() ?? User::factory()->create(['role' => 'owner']);

        $production = EnvironmentType::firstOrCreate(['name' => 'Production'], ['color' => 'red', 'sort_order' => 0]);
        $staging = EnvironmentType::firstOrCreate(['name' => 'Staging'], ['color' => 'yellow', 'sort_order' => 1]);

        $this->seedApp('Acme Storefront', $owner, [
            $production->id => [
                'APP_NAME' => 'Acme Storefront',
                'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
                'DB_PASSWORD' => 'demo-prod-db-password',
                'STRIPE_KEY' => 'pk_live_demo_storefront',
                'STRIPE_SECRET' => 'sk_live_demo_storefront',
                'MAIL_PASSWORD' => 'demo-mail-password',
                'SENTRY_LARAVEL_DSN' => 'https://demo@sentry.example/1',
            ],
            $staging->id => [
                'APP_NAME' => 'Acme Storefront (staging)',
                'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
                'DB_PASSWORD' => 'demo-staging-db-password',
                'STRIPE_SECRET' => 'sk_test_demo_storefront',
            ],
        ], [
            ['STRIPE_SECRET', $production->id, 'Committed to the storefront repo in a1b2c3d', RotationSource::MCP, 9],
            ['DB_PASSWORD', $production->id, 'Pasted into the #ops Slack channel', RotationSource::WEB, 3],
            ['MAIL_PASSWORD', $production->id, 'Printed in a CI log on the deploy pipeline', RotationSource::MCP, 1],
        ], rotated: ['APP_KEY', $production->id, 'Shared in a screen recording', 20]);

        $this->seedApp('Acme Admin API', $owner, [
            $production->id => [
                'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
                'JWT_SECRET' => 'demo-jwt-secret',
                'AWS_SECRET_ACCESS_KEY' => 'demo-aws-secret',
                'LOG_LEVEL' => 'warning',
            ],
        ], [
            ['AWS_SECRET_ACCESS_KEY', $production->id, 'Found in a .env committed to a fork', RotationSource::MCP, 0],
        ]);
    }

    /**
     * @param  array<int, array<string, string>>  $environments  values keyed by environment type id
     * @param  list<array{0: string, 1: int, 2: string, 3: RotationSource, 4: int}>  $openFlags  key, environment type id, reason, source, days ago
     * @param  array{0: string, 1: int, 2: string, 3: int}|null  $rotated  key, environment type id, reason, days ago
     */
    private function seedApp(string $name, User $owner, array $environments, array $openFlags, ?array $rotated = null): void
    {
        $app = App::firstOrCreate(['name' => $name]);
        $environmentIds = [];

        foreach (array_keys($environments) as $index => $typeId) {
            $type = EnvironmentType::findOrFail($typeId);
            $environment = $app->environments()->where('environment_type_id', $typeId)->first()
                ?? ($index === 0 ? $app->environments()->whereNull('environment_type_id')->first() : null);

            if ($environment === null) {
                $environment = $app->environments()->create(['environment_type_id' => $typeId, 'label' => $type->name]);
            } else {
                $environment->update(['environment_type_id' => $typeId]);
            }

            $environmentIds[$typeId] = $environment->id;

            $order = 0;
            foreach ($environments[$typeId] as $key => $value) {
                $variable = $app->variables()->firstOrCreate(
                    ['key' => $key, 'environment_id' => $environment->id],
                    ['sort_order' => ++$order],
                );

                if (!$variable->versions()->exists()) {
                    $variable->versions()->create(['value' => $value, 'user_id' => $owner->id]);
                }
            }
        }

        foreach ($openFlags as [$key, $typeId, $reason, $source, $daysAgo]) {
            $this->flag($app, $environmentIds[$typeId], $key, $reason, $source, $owner, $daysAgo);
        }

        if ($rotated !== null) {
            [$key, $typeId, $reason, $daysAgo] = $rotated;
            $this->flag($app, $environmentIds[$typeId], $key, $reason, RotationSource::WEB, $owner, $daysAgo)
                ?->resolve(RotationResolution::ROTATED, $owner);
        }
    }

    /**
     * Flag a variable unless it has ever been flagged, so reruns add nothing.
     */
    private function flag(App $app, int $environmentId, string $key, string $reason, RotationSource $source, User $owner, int $daysAgo): ?RotationRequest
    {
        $variable = Variable::where('app_id', $app->id)->where('environment_id', $environmentId)->where('key', $key)->firstOrFail();

        if ($variable->rotationRequests()->exists()) {
            return null;
        }

        $request = RotationRequest::create([
            'variable_id' => $variable->id,
            'environment_id' => $environmentId,
            'app_id' => $app->id,
            'reason' => $reason,
            'source' => $source,
            'flagged_fingerprint' => $variable->versions()->latest('id')->value('fingerprint'),
            'requested_by' => $owner->id,
        ]);

        $request->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $request;
    }
}
