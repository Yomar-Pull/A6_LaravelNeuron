<?php

namespace Database\Factories;

use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * El tenant lo pone el contexto (BelongsToTenant).
 *
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $slug = fake()->unique()->slug(1);

        return ['slug' => $slug, 'nombre' => ucfirst($slug)];
    }
}
