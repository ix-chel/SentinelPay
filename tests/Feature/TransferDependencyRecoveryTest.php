<?php

use App\Jobs\TransactionNotificationJob;
use App\Models\Account;
use App\Services\TransactionNotificationOutbox;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->sender = Account::factory()->withBalance('100.00')->usd()->create();
    $this->receiver = Account::factory()->withBalance('0.00')->usd()->create();
    $this->withToken($this->sender->user->createToken('dependency-test')->plainTextToken);
    $this->transfer = [
        'sender_account_id' => $this->sender->id,
        'receiver_account_id' => $this->receiver->id,
        'amount' => '10.00',
        'currency' => 'USD',
        'idempotency_key' => (string) Str::uuid(),
    ];
});

it('commits, replays, and rejects a conflicting amount when the idempotency cache fails', function () {
    $store = new class extends ArrayStore
    {
        public int $failedReads = 0;

        public int $failedWrites = 0;

        public function get($key)
        {
            if (str_starts_with($key, 'idempotency:')) {
                $this->failedReads++;
                throw new RuntimeException('Cache read unavailable');
            }

            return parent::get($key);
        }

        public function put($key, $value, $seconds)
        {
            if (str_starts_with($key, 'idempotency:')) {
                $this->failedWrites++;
                throw new RuntimeException('Cache write unavailable');
            }

            return parent::put($key, $value, $seconds);
        }
    };

    Cache::extend('failing-idempotency', fn ($app) => $app['cache']->repository($store));
    config([
        'cache.default' => 'failing-idempotency',
        'cache.stores.failing-idempotency' => ['driver' => 'failing-idempotency'],
    ]);

    $id = $this->postJson('/api/v1/transfers', $this->transfer)->assertCreated()->json('data.transaction_id');
    $this->postJson('/api/v1/transfers', $this->transfer)
        ->assertCreated()
        ->assertJsonPath('data.transaction_id', $id);
    $this->postJson('/api/v1/transfers', [...$this->transfer, 'amount' => '11.00'])
        ->assertConflict()
        ->assertJsonPath('error', 'IDEMPOTENCY_CONFLICT');

    expect($store->failedReads)->toBe(3)
        ->and($store->failedWrites)->toBe(2)
        ->and($this->sender->fresh()->balance)->toBe('90.00')
        ->and($this->receiver->fresh()->balance)->toBe('10.00');
    $this->assertDatabaseCount('transactions', 1);
    $this->assertDatabaseCount('ledgers', 2);
    $this->assertDatabaseCount('transaction_notification_outbox', 1);
});

it('rolls back the transfer when its notification event cannot be recorded', function () {
    $this->mock(TransactionNotificationOutbox::class)
        ->shouldReceive('record')->once()->andThrow(new RuntimeException('Outbox write failed'));

    $this->postJson('/api/v1/transfers', $this->transfer)->assertInternalServerError();

    expect($this->sender->fresh()->balance)->toBe('100.00')
        ->and($this->receiver->fresh()->balance)->toBe('0.00');
    $this->assertDatabaseCount('transactions', 0);
    $this->assertDatabaseCount('ledgers', 0);
    $this->assertDatabaseCount('transaction_notification_outbox', 0);
});

it('keeps the transfer successful during a broker outage and publishes the pending event after backoff', function () {
    $this->freezeTime();
    Bus::shouldReceive('dispatch')->once()->ordered()->andThrow(new RuntimeException('Broker unavailable'));
    Bus::shouldReceive('dispatch')->once()->ordered()->withArgs(
        fn (TransactionNotificationJob $job) => $job->afterCommit === false
            && $job->transactionId === DB::table('transaction_notification_outbox')->value('transaction_id')
    )->andReturn(0);

    $id = $this->postJson('/api/v1/transfers', $this->transfer)->assertCreated()->json('data.transaction_id');
    $this->assertDatabaseHas('transaction_notification_outbox', [
        'transaction_id' => $id, 'attempts' => 0, 'published_at' => null,
    ]);
    $this->artisan('notifications:publish')->assertFailed();
    $this->assertDatabaseHas('transaction_notification_outbox', [
        'transaction_id' => $id, 'attempts' => 1, 'published_at' => null,
    ]);
    $this->artisan('notifications:publish')->expectsOutput('Published 0 notification(s).')->assertSuccessful();

    $this->travel(31)->seconds();
    $this->artisan('notifications:publish')->expectsOutput('Published 1 notification(s).')->assertSuccessful();
    $this->artisan('notifications:publish')->expectsOutput('Published 0 notification(s).')->assertSuccessful();
    $this->assertDatabaseHas('transaction_notification_outbox', ['transaction_id' => $id, 'attempts' => 2]);
    expect(DB::table('transaction_notification_outbox')->where('transaction_id', $id)->value('published_at'))->not->toBeNull();
    expect($this->sender->fresh()->balance)->toBe('90.00');
    $this->assertDatabaseCount('ledgers', 2);
});

it('records backoff when a PostgreSQL queue rejects the insert on the same connection', function () {
    config([
        'queue.default' => 'database',
        'queue.connections.database.table' => 'unavailable_notification_jobs',
    ]);

    $id = $this->postJson('/api/v1/transfers', $this->transfer)->assertCreated()->json('data.transaction_id');
    $this->artisan('notifications:publish')->assertFailed();
    $this->assertDatabaseHas('transaction_notification_outbox', [
        'transaction_id' => $id, 'attempts' => 1, 'published_at' => null,
    ]);
});

it('keeps events pending when the configured queue defers the actual enqueue', function () {
    config(['queue.default' => 'deferred']);
    Bus::shouldReceive('dispatch')->never();

    $id = $this->postJson('/api/v1/transfers', $this->transfer)->assertCreated()->json('data.transaction_id');
    $this->artisan('notifications:publish')->assertFailed();
    $this->assertDatabaseHas('transaction_notification_outbox', [
        'transaction_id' => $id, 'attempts' => 1, 'published_at' => null,
    ]);
});
