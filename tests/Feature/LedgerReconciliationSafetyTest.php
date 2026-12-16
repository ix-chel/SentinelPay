<?php

use App\Models\Account;
use App\Models\Ledger;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

describe('Phase 2 — Ledger Reconciliation Safety', function () {

    it('ensures an account with a valid opening balance is not incorrectly reset to zero', function () {
        $user = User::factory()->create();
        $account = Account::factory()->withBalance('10000.00')->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);

        // Audit the newly seeded account with $10,000 opening balance and zero transfers
        $this->artisan('audit:ledger', ['--account' => $account->id])
            ->expectsOutputToContain('All accounts passed financial integrity check')
            ->assertExitCode(0);

        // Run --fix --force and verify balance is NOT reset to 0
        $this->artisan('audit:ledger', [
            '--account' => $account->id,
            '--fix'     => true,
            '--force'   => true,
        ])->assertExitCode(0);

        $account->refresh();
        expect((float) $account->balance)->toBe(10000.00)
            ->and((float) $account->opening_balance)->toBe(10000.00);
    });

    it('reports actual balance discrepancy accurately when account balance drifts', function () {
        $user = User::factory()->create();
        $account = Account::factory()->withBalance('1000.00')->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);

        // Manually corrupt account balance (simulate out-of-band write / drift)
        DB::table('accounts')->where('id', $account->id)->update(['balance' => '1500.00']);

        // Audit must catch the discrepancy
        $this->artisan('audit:ledger', ['--account' => $account->id])
            ->expectsOutputToContain('DISCREPANCIES DETECTED')
            ->expectsOutputToContain('drift=+500.00')
            ->assertExitCode(1);

        $account->refresh();
        expect((float) $account->balance)->toBe(1500.00); // Unmodified by read-only audit
    });

    it('safely reconciles drifted account balance when verified baseline exists without violating financial invariants', function () {
        $user = User::factory()->create();
        $account = Account::factory()->withBalance('2500.00')->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);

        // Simulate drift
        DB::table('accounts')->where('id', $account->id)->update(['balance' => '2300.00']);

        // Run safe --fix
        $this->artisan('audit:ledger', [
            '--account' => $account->id,
            '--fix'     => true,
            '--force'   => true,
        ])->expectsOutputToContain('Fixed account')
          ->expectsOutputToContain('All discrepancies reconciled')
          ->assertExitCode(0);

        $account->refresh();
        expect((float) $account->balance)->toBe(2500.00)
            ->and((float) $account->opening_balance)->toBe(2500.00);
    });

    it('refuses to automatically overwrite balance when ledger history / baseline is incomplete', function () {
        $user = User::factory()->create();
        $account = Account::factory()->withBalance('3000.00')->create([
            'user_id' => $user->id,
            'currency' => 'USD',
        ]);

        // Nullify baseline to simulate incomplete ledger history
        DB::table('accounts')->where('id', $account->id)->update([
            'opening_balance' => null,
            'balance'         => '3500.00',
        ]);

        // Attempting to run --fix must refuse automatic overwrite to prevent corruption
        $this->artisan('audit:ledger', [
            '--account' => $account->id,
            '--fix'     => true,
            '--force'   => true,
        ])->expectsOutputToContain('INCOMPLETE ledger history')
          ->expectsOutputToContain('automatic fix disabled to prevent balance corruption')
          ->assertExitCode(1);

        // Account balance MUST remain untouched
        $account->refresh();
        expect((float) $account->balance)->toBe(3500.00);
    });

    it('preserves existing transfer ledger entries and maintains consistency through reconciliation', function () {
        $sender = Account::factory()->withBalance('2000.00')->create(['currency' => 'USD']);
        $receiver = Account::factory()->withBalance('500.00')->create(['currency' => 'USD']);

        $service = app(TransferService::class);
        $service->transfer(
            senderAccountId:   $sender->id,
            receiverAccountId: $receiver->id,
            amount:            '400.00',
            currency:          'USD',
            idempotencyKey:    Str::uuid()->toString(),
        );

        // Both accounts must pass audit
        $this->artisan('audit:ledger', ['--account' => $sender->id])
            ->assertExitCode(0);

        $this->artisan('audit:ledger', ['--account' => $receiver->id])
            ->assertExitCode(0);

        $sender->refresh();
        $receiver->refresh();

        expect((float) $sender->balance)->toBe(1600.00)
            ->and((float) $sender->opening_balance)->toBe(2000.00)
            ->and((float) $receiver->balance)->toBe(900.00)
            ->and((float) $receiver->opening_balance)->toBe(500.00);
    });

});
