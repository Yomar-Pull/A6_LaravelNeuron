<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\ConversationSummary;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConversationSummary>
 */
class ConversationSummaryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'conversacion_id' => Conversation::factory(),
            'contenido' => fake()->paragraph(),
            'ultimo_mensaje_id' => 0,
        ];
    }
}
