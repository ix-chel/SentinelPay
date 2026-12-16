<?php

use App\Jobs\TransactionNotificationJob;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

describe('Phase 5 — Logging & Data Minimization', function () {

    it('ensures notification logs do not expose raw customer emails or account balances', function () {
        Log::spy();

        $senderUser = User::factory()->create(['email' => 'alice.smith@sentinelpay.io']);
        $receiverUser = User::factory()->create(['email' => 'bob.jones@sentinelpay.io']);

        $sender = Account::factory()->withBalance('5000.00')->create([
            'user_id' => $senderUser->id,
            'currency' => 'USD',
        ]);
        $receiver = Account::factory()->withBalance('1000.00')->create([
            'user_id' => $receiverUser->id,
            'currency' => 'USD',
        ]);

        $service = app(TransferService::class);
        $tx = $service->transfer(
            senderAccountId:   $sender->id,
            receiverAccountId: $receiver->id,
            amount:            '500.00',
            currency:          'USD',
            idempotencyKey:    Str::uuid()->toString(),
        );

        // Execute notification job directly
        $job = new TransactionNotificationJob($tx->id);
        $job->handle();

        // 1. Verify raw emails are NEVER logged
        Log::shouldHaveReceived('info')
            ->withArgs(function ($message, $context) {
                if (str_contains($message, '[Notification]')) {
                    // Raw emails must NOT appear anywhere in context values
                    foreach ($context as $key => $val) {
                        if (is_string($val)) {
                            expect($val)->not->toBe('alice.smith@sentinelpay.io')
                                ->and($val)->not->toBe('bob.jones@sentinelpay.io');
                        }
                    }
                    // Account balances must NOT be exposed in notification logs
                    expect($context)->not->toHaveKey('new_balance')
                        ->and($context)->not->toHaveKey('balance');

                    // Correlation ID must be attached
                    expect($context)->toHaveKey('correlation_id')
                        ->and($context)->toHaveKey('transaction_id');
                }
                return true;
            });
    });

    it('ensures routine transfer logs attach correlation IDs and avoid logging credentials or balances', function () {
        Log::spy();

        $sender = Account::factory()->withBalance('2000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('500.00')->create(['currency' => 'USD']);
        $idempotencyKey = 'test-corr-' . Str::uuid()->toString();

        $service = app(TransferService::class);
        $service->transfer(
            senderAccountId:   $sender->id,
            receiverAccountId: $receiver->id,
            amount:            '250.00',
            currency:          'USD',
            idempotencyKey:    $idempotencyKey,
        );

        // Verify Transfer completed log
        Log::shouldHaveReceived('info')
            ->withArgs(function ($message, $context) use ($idempotencyKey) {
                if ($message === '[Transfer] Transfer completed successfully inside DB transaction.') {
                    expect($context)->toHaveKey('correlation_id')
                        ->and($context['correlation_id'])->toBe($idempotencyKey)
                        ->and($context)->not->toHaveKey('secret')
                        ->and($context)->not->toHaveKey('new_balance')
                        ->and($context)->not->toHaveKey('password');
                }
                return true;
            });
    });

});
