<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Conversation>
 */
class ConversationFactory extends Factory
{
    /**
     * Por defecto, un tenant nuevo y un usuario suyo (la base exige que el autor sea de ese tenant).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'user_id' => fn (array $attributes) => User::factory()->for(Tenant::findOrFail($attributes['tenant_id']))->create()->id,
            'titulo' => fake()->sentence(3),
        ];
    }
}
