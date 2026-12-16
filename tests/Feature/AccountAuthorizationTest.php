<?php

use App\Models\Account;
use App\Models\ApiClient;
use App\Models\Ledger;
use App\Models\Transaction;
use App\Models\User;
use App\Support\HmacSigner;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Str;

describe('Account Authorization & Ownership Boundaries', function () {

    it('allows owner to query their own account balance', function () {
        $user = User::factory()->create();
        $account = Account::factory()->withBalance('1250.00')->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/v1/accounts/{$account->id}/balance");

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'account_id' => $account->id,
                    'balance' => '1250.00',
                    'currency' => 'USD',
                    'is_active' => true,
                ],
            ]);
    });

    it('forbids a user from querying another users account balance', function () {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $bobAccount = Account::factory()->withBalance('5000.00')->create([
            'user_id' => $bob->id,
        ]);

        $aliceToken = $alice->createToken('alice-token')->plainTextToken;

        // Alice attempts to inspect Bob's balance
        $response = $this->withHeader('Authorization', "Bearer {$aliceToken}")
            ->getJson("/api/v1/accounts/{$bobAccount->id}/balance");

        $response->assertStatus(403)
            ->assertJson([
                'status' => 'error',
                'error' => 'FORBIDDEN',
                'message' => 'This account does not belong to you.',
            ]);
    });

    it('allows owner to query their own transactions', function () {
        $user = User::factory()->create();
        $account = Account::factory()->withBalance('2000.00')->create([
            'user_id' => $user->id,
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/v1/accounts/{$account->id}/transactions");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => [
                    'data',
                    'current_page',
                    'total',
                ],
            ]);
    });

    it('forbids a user from querying another users transaction history', function () {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $bobAccount = Account::factory()->withBalance('5000.00')->create([
            'user_id' => $bob->id,
        ]);

        $aliceToken = $alice->createToken('alice-token')->plainTextToken;

        // Alice attempts to inspect Bob's transaction history
        $response = $this->withHeader('Authorization', "Bearer {$aliceToken}")
            ->getJson("/api/v1/accounts/{$bobAccount->id}/transactions");

        $response->assertStatus(403)
            ->assertJson([
                'status' => 'error',
                'error' => 'FORBIDDEN',
                'message' => 'This account does not belong to you.',
            ]);
    });

    it('rejects unauthenticated requests to balance and transaction endpoints', function () {
        $account = Account::factory()->create();

        $this->getJson("/api/v1/accounts/{$account->id}/balance")
            ->assertStatus(401);

        $this->getJson("/api/v1/accounts/{$account->id}/transactions")
            ->assertStatus(401);
    });

    it('forbids authenticated user from transferring funds out of an account they do not own', function () {
        $alice = User::factory()->create();
        $bob = User::factory()->create();

        $bobAccount = Account::factory()->withBalance('1000.00')->create([
            'user_id' => $bob->id,
            'currency' => 'USD',
        ]);
        $charlieAccount = Account::factory()->withBalance('0.00')->create([
            'currency' => 'USD',
        ]);

        $aliceToken = $alice->createToken('alice-token')->plainTextToken;

        $payload = [
            'sender_account_id' => $bobAccount->id, // Bob's account
            'receiver_account_id' => $charlieAccount->id,
            'amount' => '100.00',
            'currency' => 'USD',
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $secret = config('sentinelpay.hmac_secret');
        $signature = hash_hmac('sha256', json_encode($payload), $secret);

        // Alice sends a request with her Sanctum token + valid HMAC signature, trying to debit Bob's account
        $response = $this->withHeader('Authorization', "Bearer {$aliceToken}")
            ->postJson('/api/v1/transfers', $payload, [
                'X-Signature' => $signature,
            ]);

        $response->assertStatus(403)
            ->assertJson([
                'status' => 'error',
                'error' => 'FORBIDDEN',
                'message' => 'This account does not belong to you.',
            ]);

        // Verify Bob's balance is untouched
        $bobAccount->refresh();
        expect((float) $bobAccount->balance)->toBe(1000.00);
        expect(Transaction::count())->toBe(0);
    });

    it('allows authenticated user to transfer funds out of their own account with Bearer token only', function () {
        $alice = User::factory()->create();
        $aliceAccount = Account::factory()->withBalance('1000.00')->create([
            'user_id' => $alice->id,
            'currency' => 'USD',
        ]);
        $bobAccount = Account::factory()->withBalance('0.00')->create([
            'currency' => 'USD',
        ]);

        $aliceToken = $alice->createToken('alice-token')->plainTextToken;

        $payload = [
            'sender_account_id' => $aliceAccount->id,
            'receiver_account_id' => $bobAccount->id,
            'amount' => '150.00',
            'currency' => 'USD',
            'idempotency_key' => Str::uuid()->toString(),
        ];

        // Browser / user session sends ONLY the Sanctum Bearer token (no HMAC secret required)
        $response = $this->withHeader('Authorization', "Bearer {$aliceToken}")
            ->postJson('/api/v1/transfers', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'message' => 'Transfer completed successfully.',
            ]);

        $aliceAccount->refresh();
        $bobAccount->refresh();
        expect((float) $aliceAccount->balance)->toBe(850.00);
        expect((float) $bobAccount->balance)->toBe(150.00);
    });

    it('rejects HMAC-only transfer without an authorized identity', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $payload = [
            'sender_account_id' => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount' => '100.00',
            'currency' => 'USD',
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $secret = config('sentinelpay.hmac_secret');
        $signature = hash_hmac('sha256', json_encode($payload), $secret);

        // Request has HMAC signature but NO Bearer token and NO X-Client-Id header
        $response = $this->postJson('/api/v1/transfers', $payload, [
            'X-Signature' => $signature,
        ]);

        $response->assertStatus(401)
            ->assertJson([
                'status' => 'error',
                'error' => 'UNAUTHORIZED',
            ]);

        // Invariant: Failed authorization leaves zero financial side-effects
        expect(Transaction::count())->toBe(0);
        expect(Ledger::count())->toBe(0);
        $sender->refresh();
        expect((float) $sender->balance)->toBe(1000.00);
    });

    it('forbids an M2M client from debiting an account outside its authorized scope', function () {
        $clientAccount = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $victimAccount = Account::factory()->withBalance('5000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $m2mClient = ApiClient::factory()->create([
            'client_id' => 'partner_service_scoped',
            'secret' => 'partner-secret-key-32-chars-minimum',
            'allowed_account_ids' => [$clientAccount->id], // Only permitted to debit clientAccount
            'is_active' => true,
        ]);

        $payload = [
            'sender_account_id' => $victimAccount->id, // Attempt to debit victim account outside scope
            'receiver_account_id' => $receiver->id,
            'amount' => '500.00',
            'currency' => 'USD',
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $headers = HmacSigner::createHeaders($m2mClient->client_id, $m2mClient->secret, json_encode($payload));

        $response = $this->postJson('/api/v1/transfers', $payload, $headers);

        $response->assertStatus(403)
            ->assertJson([
                'status' => 'error',
                'error' => 'FORBIDDEN',
                'message' => 'M2M client is not authorized to debit this account.',
            ]);

        $victimAccount->refresh();
        expect((float) $victimAccount->balance)->toBe(5000.00);
        expect(Transaction::count())->toBe(0);
        expect(Ledger::count())->toBe(0);
    });

    it('allows authorized M2M client to transfer funds within its permitted scope', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $m2mClient = ApiClient::factory()->create([
            'client_id' => 'legit_m2m_client',
            'secret' => 'legit-secret-key-32-chars-minimum',
            'allowed_account_ids' => [$sender->id],
            'is_active' => true,
        ]);

        $payload = [
            'sender_account_id' => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount' => '200.00',
            'currency' => 'USD',
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $headers = HmacSigner::createHeaders($m2mClient->client_id, $m2mClient->secret, json_encode($payload));

        $response = $this->postJson('/api/v1/transfers', $payload, $headers);

        $response->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'message' => 'Transfer completed successfully.',
            ]);

        $sender->refresh();
        $receiver->refresh();
        expect((float) $sender->balance)->toBe(800.00);
        expect((float) $receiver->balance)->toBe(200.00);
        expect(Transaction::count())->toBe(1);
        expect(Ledger::count())->toBe(2);
    });

    it('forbids inactive M2M client from executing transfers', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $m2mClient = ApiClient::factory()->inactive()->create([
            'client_id' => 'revoked_partner',
            'secret' => 'revoked-secret-key-32-chars',
            'allowed_account_ids' => [$sender->id],
        ]);

        $payload = [
            'sender_account_id' => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount' => '100.00',
            'currency' => 'USD',
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $headers = HmacSigner::createHeaders($m2mClient->client_id, $m2mClient->secret, json_encode($payload));

        $response = $this->postJson('/api/v1/transfers', $payload, $headers);

        $response->assertStatus(401);
        expect(Transaction::count())->toBe(0);
    });

    it('allows owner to list all their accounts via GET /api/v1/accounts', function () {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $account1 = Account::factory()->withBalance('1000.00')->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);
        $account2 = Account::factory()->withBalance('500.00')->create([
            'user_id' => $user->id,
            'currency' => 'EUR',
        ]);
        $otherAccount = Account::factory()->withBalance('9999.00')->create([
            'user_id' => $otherUser->id,
            'currency' => 'USD',
        ]);

        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/accounts');

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
            ]);

        $accountIds = collect($response->json('data'))->pluck('id');
        expect($accountIds)->toContain($account1->id);
        expect($accountIds)->toContain($account2->id);
        expect($accountIds)->not->toContain($otherAccount->id);
    });

    it('keeps seeded Alice and Bob accounts isolated by Sanctum identity', function () {
        $this->seed(DatabaseSeeder::class);

        $aliceLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'alice@sentinelpay.io',
            'password' => config('sentinelpay.demo_user_password'),
        ])->assertStatus(200);

        $bobLogin = $this->postJson('/api/v1/auth/login', [
            'email' => 'bob@sentinelpay.io',
            'password' => config('sentinelpay.demo_user_password'),
        ])->assertStatus(200);

        $aliceToken = $aliceLogin->json('data.token');
        $bobToken = $bobLogin->json('data.token');
        $aliceAccountId = $aliceLogin->json('data.user.accounts.0.id');
        $bobAccountId = $bobLogin->json('data.user.accounts.0.id');

        $this->withHeader('Authorization', "Bearer {$aliceToken}")
            ->getJson("/api/v1/accounts/{$aliceAccountId}/balance")
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$aliceToken}")
            ->getJson("/api/v1/accounts/{$bobAccountId}/balance")
            ->assertStatus(403);

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$bobToken}")
            ->getJson("/api/v1/accounts/{$bobAccountId}/balance")
            ->assertStatus(200);

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$bobToken}")
            ->getJson("/api/v1/accounts/{$aliceAccountId}/transactions")
            ->assertStatus(403);
    });

});
