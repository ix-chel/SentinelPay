<?php

namespace Database\Factories;

use App\Models\ApiClient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class ApiClientFactory extends Factory
{
    protected $model = ApiClient::class;

    public function definition(): array
    {
        return [
            'client_id'           => 'client_' . Str::random(12),
            'name'                => $this->faker->company(),
            'secret'              => Str::random(32),
            'allowed_account_ids' => ['*'],
            'is_active'           => true,
        ];
    }

    public function withAllowedAccounts(array $accountIds): static
    {
        return $this->state(['allowed_account_ids' => $accountIds]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
