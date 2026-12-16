<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\ApiClient;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with demo accounts and API tokens for testing.
     */
    public function run(): void
    {
        // ── Create demo users ─────────────────────────────────────────────────
        $alice = $this->seedDemoUser('Alice Demo', config('sentinelpay.demo_sender_email'));
        $bob = $this->seedDemoUser('Bob Demo', config('sentinelpay.demo_recipient_email'));

        // ── Create accounts ───────────────────────────────────────────────────
        $aliceAccount = Account::firstOrCreate(
            ['user_id' => $alice->id, 'currency' => 'USD'],
            [
                'balance' => '10000.00',
                'opening_balance' => '10000.00',
                'is_active' => true,
            ]
        );

        $bobAccount = Account::firstOrCreate(
            ['user_id' => $bob->id, 'currency' => 'USD'],
            [
                'balance' => '5000.00',
                'opening_balance' => '5000.00',
                'is_active' => true,
            ]
        );

        // ── Issue Sanctum API tokens ──────────────────────────────────────────
        $alice->tokens()->delete();
        $bob->tokens()->delete();
        $aliceToken = $alice->createToken('alice-demo-token')->plainTextToken;
        $bobToken = $bob->createToken('bob-demo-token')->plainTextToken;

        // ── Create M2M ApiClient for HMAC Signature Testing ────────────────────
        $configuredClient = config('sentinelpay.m2m_clients.test-m2m-client', []);
        $m2mClientId = (string) config('sentinelpay.demo_m2m_client_id', 'test-m2m-client');
        $m2mClientSecret = (string) ($configuredClient['secret'] ?? '');

        $m2mClient = ApiClient::updateOrCreate(
            ['client_id' => $m2mClientId],
            [
                'name' => 'SentinelPay Demo Partner M2M Client',
                'secret' => $m2mClientSecret,
                'allowed_account_ids' => ['*'],
                'is_active' => true,
            ]
        );

        // ── Output summary ────────────────────────────────────────────────────
        $this->command->newLine();
        $this->command->info(
            '╔══════════════════════════════════════════════════════════════════╗',
        );
        $this->command->info(
            '║               SentinelPay — Demo Seed Complete                  ║',
        );
        $this->command->info(
            '╚══════════════════════════════════════════════════════════════════╝',
        );
        $this->command->newLine();

        $this->command->table(
            ['User', 'Email', 'Account ID', 'Balance'],
            [
                [
                    'Alice',
                    'alice@sentinelpay.io',
                    $aliceAccount->id,
                    '$10,000.00 USD',
                ],
                [
                    'Bob',
                    'bob@sentinelpay.io',
                    $bobAccount->id,
                    ' $5,000.00 USD',
                ],
            ],
        );

        $this->command->newLine();
        $this->command->warn(
            '⚠️  Save these credentials now for testing:',
        );
        $this->command->newLine();
        $this->command->line('  <fg=yellow>CHANNEL A — SANCTUM BEARER TOKENS:</>');
        $this->command->line(
            '  <fg=cyan>Alice Bearer token:</> '.$aliceToken,
        );
        $this->command->line('  <fg=cyan>Bob   Bearer token:</> '.$bobToken);
        $this->command->line('  Header:  Authorization: Bearer <token>');
        if ($this->shouldSeedDemoPassword()) {
            $this->command->line(
                '  <fg=cyan>Demo password:</> '.config('sentinelpay.demo_user_password'),
            );
        }
        $this->command->newLine();

        $this->command->line('  <fg=yellow>CHANNEL B — M2M HMAC CREDENTIALS:</>');
        $this->command->line('  <fg=cyan>Client ID:</> '.$m2mClient->client_id);
        $this->command->line('  <fg=cyan>Client Secret:</> Use M2M_CLIENT_SECRET from your environment.');
        $this->command->line('  Header:  X-Client-Id: '.$m2mClient->client_id);
        $this->command->line('  Header:  X-Signature: <hmac-sha256-signature>');
        $this->command->newLine();

        $this->command->info(
            '  Test UUIDs (copy into load_test_transfer.php):',
        );
        $this->command->line(
            '  $senderId   = \''.$aliceAccount->id.'\'; // Alice',
        );
        $this->command->line(
            '  $receiverId = \''.$bobAccount->id.'\';   // Bob',
        );
        $this->command->newLine();
    }

    private function seedDemoUser(string $name, string $email): User
    {
        $user = User::firstOrNew(['email' => $email]);
        $user->name = $name;

        if (! $user->exists || $this->shouldSeedDemoPassword()) {
            $user->password = Hash::make($this->demoPassword());
        }

        $user->save();

        return $user;
    }

    private function shouldSeedDemoPassword(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    private function demoPassword(): string
    {
        if ($this->shouldSeedDemoPassword()) {
            return (string) config('sentinelpay.demo_user_password', 'password');
        }

        return Str::password(64);
    }
}
