<?php

use App\Models\App;
use App\Models\RotationRequest;
use Database\Seeders\RotationDemoSeeder;

test('the demo seeder creates flagged apps and can run twice', function () {
    $this->seed(RotationDemoSeeder::class);
    $this->seed(RotationDemoSeeder::class);

    expect(App::whereIn('name', ['Acme Storefront', 'Acme Admin API'])->count())->toBe(2)
        ->and(RotationRequest::whereNull('resolved_at')->count())->toBe(4)
        ->and(RotationRequest::whereNotNull('resolved_at')->count())->toBe(1);
});
