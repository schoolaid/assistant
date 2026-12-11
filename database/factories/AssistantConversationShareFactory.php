<?php

namespace SchoolAid\Assistant\Database\Factories;

use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantConversationShare;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Un enlace activo a una conversación nueva, cortado en el mensaje 0 (el test que lea mensajes fija `up_to_message_id`).
 *
 * @extends Factory<AssistantConversationShare>
 */
class AssistantConversationShareFactory extends Factory
{
    protected $model = AssistantConversationShare::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'conversation_id' => AssistantConversation::factory(),
            'user_id' => fn (array $attributes): int => (int) AssistantConversation::query()->find($attributes['conversation_id'])->user_id,
            'token' => Str::random(AssistantConversationShare::TOKEN_LENGTH),
            'up_to_message_id' => 0,
            'shared_at' => now(),
            'revoked_at' => null,
        ];
    }

    public function revoked(): static
    {
        return $this->state(fn (): array => ['revoked_at' => now()]);
    }
}
