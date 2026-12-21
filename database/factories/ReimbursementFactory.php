<?php

namespace Database\Factories;

use App\Models\Reimbursement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Reimbursement>
 */
class ReimbursementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'request_key' => fake()->uuid(), 'user_id' => User::factory(),
            'household_id' => fn (array $attributes) => User::findOrFail($attributes['user_id'])->household_id,
            'description' => fake()->sentence(4), 'amount_cents' => 12500,
        ];
    }
}
