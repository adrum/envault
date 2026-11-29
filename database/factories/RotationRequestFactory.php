<?php

namespace Database\Factories;

use App\Models\Variable;
use App\Enums\RotationSource;
use App\Models\RotationRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RotationRequest>
 */
class RotationRequestFactory extends Factory
{
    protected $model = RotationRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'variable_id' => Variable::factory(),
            'environment_id' => fn (array $attributes) => Variable::find($attributes['variable_id'])?->environment_id,
            'app_id' => fn (array $attributes) => Variable::find($attributes['variable_id'])?->app_id,
            'reason' => fake()->sentence(),
            'source' => RotationSource::WEB,
        ];
    }
}
