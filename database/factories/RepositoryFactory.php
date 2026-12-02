<?php

namespace Database\Factories;

use App\Models\Repository;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Repository>
 */
class RepositoryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        $slug = fake()->unique()->slug(1);

        return ['slug' => $slug, 'github' => "yomar/{$slug}", 'ruta_raiz' => "/repos/{$slug}"];
    }
}
