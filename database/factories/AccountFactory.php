<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class AccountFactory extends Factory
{
    public function definition(): array
    {
        $bal = $this->faker->randomFloat(2, 100, 100000);
        return [
            'user_id'         => User::factory(),
            'opening_balance' => $bal,
            'balance'         => $bal,
            'currency'        => 'USD',
            'is_active'       => true,
        ];
    }

    public function withBalance(string|float $balance): static
    {
        return $this->state([
            'opening_balance' => $balance,
            'balance'         => $balance,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function usd(): static
    {
        return $this->state(['currency' => 'USD']);
    }
}
