<?php

use App\Models\Account;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('offers each demo operator the other active demo account', function () {
    $alice = User::factory()->create(['email' => config('sentinelpay.demo_sender_email')]);
    $bob = User::factory()->create(['email' => config('sentinelpay.demo_recipient_email')]);
    $aliceAccount = Account::factory()->for($alice)->usd()->create();
    $bobAccount = Account::factory()->for($bob)->usd()->create();
    $otherUser = User::factory()->create();

    Sanctum::actingAs($alice);
    $this->getJson('/api/v1/accounts')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $aliceAccount->id)
        ->assertJsonPath('demo_recipient', ['id' => $bobAccount->id, 'currency' => 'USD', 'name' => 'Bob Demo']);

    Sanctum::actingAs($bob);
    $this->getJson('/api/v1/accounts')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $bobAccount->id)
        ->assertJsonPath('demo_recipient', ['id' => $aliceAccount->id, 'currency' => 'USD', 'name' => 'Alice Demo']);

    $aliceAccount->update(['is_active' => false]);
    $this->getJson('/api/v1/accounts')->assertOk()->assertJsonMissingPath('demo_recipient');
    $aliceAccount->update(['is_active' => true]);

    Sanctum::actingAs($otherUser);
    $this->getJson('/api/v1/accounts')->assertOk()->assertJsonMissingPath('demo_recipient');

    app()->instance('env', 'production');
    Sanctum::actingAs($bob);
    $this->getJson('/api/v1/accounts')->assertOk()->assertJsonMissingPath('demo_recipient');
});
