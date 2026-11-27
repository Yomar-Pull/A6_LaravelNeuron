<?php

namespace Database\Factories;

use App\Models\Agent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * El tenant lo pone el contexto (BelongsToTenant).
 *
 * @extends Factory<Agent>
 */
class AgentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['slug' => fake()->unique()->slug(1), 'descripcion' => fake()->sentence()];
    }
}
