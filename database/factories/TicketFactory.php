<?php

namespace Database\Factories;

use App\Enums\Channel;
use App\Enums\TicketStatus;
use App\Models\Team;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ticket>
 */
class TicketFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'external_message_id' => fake()->uuid(),
            'content_hash' => fake()->sha256(),
            'status' => TicketStatus::New,
            'channel' => Channel::Email,
            'subject' => fake()->sentence(),
            'body' => fake()->paragraph(),
            'customer_email' => fake()->safeEmail(),
            'sla_due_at' => now()->addHours(4),
        ];
    }
}
