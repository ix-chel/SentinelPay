<?php

use App\Jobs\TransactionNotificationJob;
use App\Models\Account;
use App\Services\TransactionNotificationOutbox;
use App\Services\TransferService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('publishes an available notification while another relay holds an outbox row lock', function () {
    $sender = Account::factory()->withBalance('100.00')->usd()->create();
    $receiver = Account::factory()->withBalance('0.00')->usd()->create();
    $transfers = app(TransferService::class);
    $transfer = fn () => $transfers->transfer(
        $sender->id, $receiver->id, '10.00', 'USD', (string) Str::uuid(), 'outbox-concurrency-fixture',
    );
    $locked = $transfer();
    $available = $transfer();

    $outbox = app(TransactionNotificationOutbox::class);
    Bus::shouldReceive('dispatch')->once()->ordered()->withArgs(
        fn (TransactionNotificationJob $job) => $job->transactionId === $available->id
    )->andReturn(0);
    Bus::shouldReceive('dispatch')->once()->ordered()->withArgs(
        fn (TransactionNotificationJob $job) => $job->transactionId === $locked->id
    )->andReturn(0);

    config(['database.connections.outbox_peer' => DB::connection()->getConfig()]);
    $peer = DB::connection('outbox_peer');
    $peer->beginTransaction();
    try {
        $peer->table('transaction_notification_outbox')->where('transaction_id', $locked->id)->lockForUpdate()->first();
        DB::statement("SET lock_timeout = '500ms'");
        expect($outbox->publishNext())->toBeTrue()
            ->and($outbox->publishNext())->toBeNull();
    } finally {
        $peer->rollBack();
        DB::purge('outbox_peer');
        DB::statement('RESET lock_timeout');
    }

    expect($outbox->publishNext())->toBeTrue()
        ->and($outbox->publishNext())->toBeNull();
});
