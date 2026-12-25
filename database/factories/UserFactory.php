<?php

namespace Database\Factories;

use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return ['team_id' => Team::factory(), 'name' => fake()->name(), 'email' => fake()->unique()->safeEmail()];
    }
}
