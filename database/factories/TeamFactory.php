<?php

namespace Database\Factories;

use App\Models\Team;
use App\WebhookSignature;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Team>
 */
class TeamFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => fake()->company(), 'webhook_secret' => WebhookSignature::newSecret()];
    }
}
