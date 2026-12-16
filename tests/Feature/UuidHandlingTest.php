<?php

use App\Models\Account;
use App\Models\User;
use Illuminate\Support\Str;

describe('Phase 4 — UUID Handling & Identifier Integrity', function () {

    it('accepts and preserves full string UUIDs for sender and receiver accounts', function () {
        $user = User::factory()->create();
        $sender = Account::factory()->withBalance('1000.00')->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);
        $token = $user->createToken('test-token')->plainTextToken;

        $payload = [
            'sender_account_id'   => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount'              => '100.00',
            'currency'            => 'USD',
            'idempotency_key'     => Str::uuid()->toString(),
        ];

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/transfers', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'data'   => [
                    'sender_id'   => $sender->id,
                    'receiver_id' => $receiver->id,
                ],
            ]);

        // Verify database holds exact 36-character string UUIDs
        $this->assertDatabaseHas('transactions', [
            'sender_id'   => $sender->id,
            'receiver_id' => $receiver->id,
        ]);
    });

    it('rejects invalid or non-UUID account identifiers with 422 Unprocessable Entity', function () {
        $user = User::factory()->create();
        $account = Account::factory()->withBalance('1000.00')->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        // 1. Integer-like sender ID (simulating legacy parseInt distortion)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/transfers', [
                'sender_account_id'   => '12345',
                'receiver_account_id' => $account->id,
                'amount'              => '100.00',
                'currency'            => 'USD',
                'idempotency_key'     => Str::uuid()->toString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sender_account_id']);

        // 2. NaN string (simulating parseInt("019c8b01-...") -> NaN)
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/transfers', [
                'sender_account_id'   => $account->id,
                'receiver_account_id' => 'NaN',
                'amount'              => '100.00',
                'currency'            => 'USD',
                'idempotency_key'     => Str::uuid()->toString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['receiver_account_id']);

        // 3. Truncated UUID
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/transfers', [
                'sender_account_id'   => substr($account->id, 0, 10),
                'receiver_account_id' => $account->id,
                'amount'              => '100.00',
                'currency'            => 'USD',
                'idempotency_key'     => Str::uuid()->toString(),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sender_account_id']);
    });

    it('verifies frontend assets do not contain parseInt on UUID identifiers', function () {
        $jsPath = resource_path('js/sentinelpay.js');
        $this->assertFileExists($jsPath);

        $jsContent = file_get_contents($jsPath);

        // Ensure parseInt is NOT used on account identifiers
        expect($jsContent)->not->toContain('parseInt(senderId)')
            ->and($jsContent)->not->toContain('parseInt(receiverId)')
            ->and($jsContent)->not->toContain('parseInt(id)');
    });

});
