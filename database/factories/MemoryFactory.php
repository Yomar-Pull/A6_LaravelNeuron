<?php

namespace Database\Factories;

use App\Models\Memory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Memory>
 */
class MemoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'user_id' => fn (array $attributes) => User::factory()->for(Tenant::findOrFail($attributes['tenant_id']))->create()->id,
            'repositorio' => null,
            'contenido' => fake()->sentence(),
        ];
    }
}
