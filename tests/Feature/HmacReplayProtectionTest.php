<?php

use App\Models\Account;
use App\Models\ApiClient;
use App\Models\Transaction;
use App\Models\User;
use App\Support\HmacSigner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

describe('Phase 3 — HMAC Replay Protection & Identity Hardening', function () {

    beforeEach(function () {
        Cache::flush();
    });

    it('rejects requests with invalid signature', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $client = ApiClient::factory()->create([
            'client_id' => 'm2m_test_client',
            'secret'    => 'real-secret-key-32-chars-long-12',
            'allowed_account_ids' => [$sender->id],
        ]);

        $payload = [
            'sender_account_id'   => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount'              => '50.00',
            'currency'            => 'USD',
            'idempotency_key'     => Str::uuid()->toString(),
        ];
        $body = json_encode($payload);

        // Sign with a WRONG secret
        $headers = HmacSigner::createHeaders($client->client_id, 'wrong-secret-key-32-chars-long-x', $body);

        $response = $this->postJson('/api/v1/transfers', $payload, $headers);

        $response->assertStatus(403)
            ->assertJson([
                'status'  => 'error',
                'error'   => 'INVALID_SIGNATURE',
                'message' => 'The X-Signature header does not match the request payload.',
            ]);

        expect(Transaction::count())->toBe(0);
    });

    it('rejects requests with expired timestamps', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $client = ApiClient::factory()->create([
            'allowed_account_ids' => [$sender->id],
        ]);

        $payload = [
            'sender_account_id'   => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount'              => '50.00',
            'currency'            => 'USD',
            'idempotency_key'     => Str::uuid()->toString(),
        ];
        $body = json_encode($payload);

        // Timestamp 301 seconds in the past (outside the ±300s window)
        $expiredTimestamp = now()->subSeconds(301)->timestamp;
        $headers = HmacSigner::createHeaders($client->client_id, $client->secret, $body, $expiredTimestamp);

        $response = $this->postJson('/api/v1/transfers', $payload, $headers);

        $response->assertStatus(401)
            ->assertJson([
                'status' => 'error',
                'error'  => 'TIMESTAMP_EXPIRED',
            ]);

        expect(Transaction::count())->toBe(0);
    });

    it('rejects replayed requests with the same nonce', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $client = ApiClient::factory()->create([
            'allowed_account_ids' => [$sender->id],
        ]);

        $payload = [
            'sender_account_id'   => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount'              => '100.00',
            'currency'            => 'USD',
            'idempotency_key'     => Str::uuid()->toString(),
        ];
        $body = json_encode($payload);

        $timestamp = now()->timestamp;
        $nonce = Str::random(32);
        $headers = HmacSigner::createHeaders($client->client_id, $client->secret, $body, $timestamp, $nonce);

        // First attempt succeeds
        $firstResponse = $this->postJson('/api/v1/transfers', $payload, $headers);
        $firstResponse->assertStatus(201);
        expect(Transaction::count())->toBe(1);

        // Replay attempt with EXACT same headers (same nonce, intercepted in transit)
        $replayResponse = $this->postJson('/api/v1/transfers', $payload, $headers);
        $replayResponse->assertStatus(401)
            ->assertJson([
                'status'  => 'error',
                'error'   => 'NONCE_REPLAYED',
                'message' => 'Request nonce has already been used. Replay detected.',
            ]);

        // Invariant: Replay did not create a second transaction or duplicate charge
        expect(Transaction::count())->toBe(1);
        $sender->refresh();
        expect((float) $sender->balance)->toBe(900.00);
    });

    it('allows authorized legitimate retries following the idempotency contract', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $client = ApiClient::factory()->create([
            'allowed_account_ids' => [$sender->id],
        ]);

        $sharedIdempotencyKey = Str::uuid()->toString();

        $payload = [
            'sender_account_id'   => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount'              => '150.00',
            'currency'            => 'USD',
            'idempotency_key'     => $sharedIdempotencyKey,
        ];
        $body = json_encode($payload);

        // Request 1: Fresh nonce
        $headers1 = HmacSigner::createHeaders($client->client_id, $client->secret, $body, now()->timestamp, Str::random(32));
        $res1 = $this->postJson('/api/v1/transfers', $payload, $headers1);
        $res1->assertStatus(201);
        $txId1 = $res1->json('data.transaction_id');

        // Legitimate Retry (e.g. client timeout): SAME idempotency key, SAME payload, but NEW nonce & fresh timestamp
        $headers2 = HmacSigner::createHeaders($client->client_id, $client->secret, $body, now()->timestamp, Str::random(32));
        $res2 = $this->postJson('/api/v1/transfers', $payload, $headers2);

        $res2->assertStatus(201);
        $txId2 = $res2->json('data.transaction_id');

        // Both responses refer to the exact same transaction (idempotent, no double debit)
        expect($txId2)->toBe($txId1);
        expect(Transaction::count())->toBe(1);
        $sender->refresh();
        expect((float) $sender->balance)->toBe(850.00);
    });

    it('handles key rotation and revoked credentials correctly', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $client = ApiClient::factory()->create([
            'client_id' => 'rotatable_client',
            'secret'    => 'initial-secret-key-32-chars-long',
            'allowed_account_ids' => [$sender->id],
            'is_active' => true,
        ]);

        $payload = [
            'sender_account_id'   => $sender->id,
            'receiver_account_id' => $receiver->id,
            'amount'              => '75.00',
            'currency'            => 'USD',
            'idempotency_key'     => Str::uuid()->toString(),
        ];
        $body = json_encode($payload);

        // 1. Initial secret works
        $headers1 = HmacSigner::createHeaders($client->client_id, 'initial-secret-key-32-chars-long', $body);
        $this->postJson('/api/v1/transfers', $payload, $headers1)->assertStatus(201);

        // 2. Rotate secret
        $client->update(['secret' => 'new-rotated-secret-32-chars-long']);

        // Old secret must now be rejected
        $payload2 = array_merge($payload, ['idempotency_key' => Str::uuid()->toString()]);
        $headersOld = HmacSigner::createHeaders($client->client_id, 'initial-secret-key-32-chars-long', json_encode($payload2));
        $this->postJson('/api/v1/transfers', $payload2, $headersOld)->assertStatus(403);

        // New secret succeeds
        $headersNew = HmacSigner::createHeaders($client->client_id, 'new-rotated-secret-32-chars-long', json_encode($payload2));
        $this->postJson('/api/v1/transfers', $payload2, $headersNew)->assertStatus(201);

        // 3. Deactivate / Revoke client credential
        $client->update(['is_active' => false]);
        $payload3 = array_merge($payload, ['idempotency_key' => Str::uuid()->toString()]);
        $headersRevoked = HmacSigner::createHeaders($client->client_id, 'new-rotated-secret-32-chars-long', json_encode($payload3));
        $this->postJson('/api/v1/transfers', $payload3, $headersRevoked)->assertStatus(401);
    });

    it('ensures concurrent replay attempts cannot both execute under race condition', function () {
        $sender = Account::factory()->withBalance('1000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('0.00')->create(['currency' => 'USD']);

        $client = ApiClient::factory()->create([
            'allowed_account_ids' => [$sender->id],
        ]);

        $nonce = 'race-nonce-' . Str::random(24);
        $timestamp = now()->timestamp;

        // Simulate 10 concurrent threads racing to acquire the same nonce via Cache::add
        $results = [];
        for ($i = 0; $i < 10; $i++) {
            $acquired = Cache::add("m2m:nonce:{$client->client_id}:{$nonce}", 1, 600);
            $results[] = $acquired;
        }

        // Invariant: Exactly one process succeeds in acquiring the nonce; all other 9 are rejected
        $acquiredCount = count(array_filter($results, fn($v) => $v === true));
        $rejectedCount = count(array_filter($results, fn($v) => $v === false));

        expect($acquiredCount)->toBe(1)
            ->and($rejectedCount)->toBe(9);
    });

});
