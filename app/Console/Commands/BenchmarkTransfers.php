<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Ledger;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferService;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BenchmarkTransfers extends Command
{
    protected $signature = 'benchmark:transfers {--requests=500 : Measured requests per workload}
        {--warmup=25 : Unmeasured new transfers before the benchmark}';

    protected $description = 'Measure transfer service latency in an isolated local PostgreSQL database';

    public function handle(TransferService $transfers): int
    {
        $connection = DB::connection();
        if (! app()->environment(['local', 'testing'])
            || $connection->getDriverName() !== 'pgsql'
            || ! in_array($connection->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true)
            || $connection->getDatabaseName() !== 'sentinelpay_benchmark') {
            $this->error('Use the local PostgreSQL database sentinelpay_benchmark in the local or testing environment.');

            return self::INVALID;
        }

        $requests = filter_var($this->option('requests'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 5000],
        ]);
        $warmup = filter_var($this->option('warmup'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 1000],
        ]);
        if ($requests === false || $warmup === false) {
            $this->error('Use 1 to 5000 requests and 0 to 1000 warm-up transfers.');

            return self::INVALID;
        }

        config(['cache.default' => 'array', 'logging.default' => 'null']);
        $expectedTransfers = $requests + $warmup + 1;
        $openingBalance = bcadd((string) $expectedTransfers, '0', 2);
        $sender = $this->createAccount('Sender', $openingBalance);
        $receiver = $this->createAccount('Receiver', '0.00');
        $transfer = fn (string $key) => $transfers->transfer($sender->id, $receiver->id, '1.00', 'USD', $key);
        $create = fn () => $transfer((string) Str::uuid());

        for ($index = 0; $index < $warmup; $index++) {
            $create();
        }

        $new = $this->measure($requests, $create);
        $retryKey = (string) Str::uuid();
        $originalId = $transfer($retryKey)->id;
        $retry = $this->measure($requests, function () use ($transfer, $retryKey, $originalId): void {
            if ($transfer($retryKey)->id !== $originalId) {
                throw new RuntimeException('The retry returned a different transaction.');
            }
        });

        $this->table(['Workload', 'Requests', 'Success/s', 'p95 (ms)', 'Errors', 'Error rate'], [
            ['New transfer', ...array_values($new)],
            ['Same-key retry', ...array_values($retry)],
        ]);

        $transactions = Transaction::where('sender_id', $sender->id)->select('id');
        $transactionCount = $transactions->count();
        $ledgerCount = Ledger::whereIn('transaction_id', $transactions)->count();
        $outboxCount = DB::table('transaction_notification_outbox')->whereIn('transaction_id', $transactions)->count();
        $this->line("Committed fixture rows: {$transactionCount} transfers, {$ledgerCount} ledger entries, {$outboxCount} outbox events.");

        $consistent = $new['errors'] === 0 && $retry['errors'] === 0
            && $transactionCount === $expectedTransfers && $ledgerCount === 2 * $expectedTransfers
            && $outboxCount === $expectedTransfers
            && $sender->fresh()->balance === '0.00' && $receiver->fresh()->balance === $openingBalance;

        return $consistent ? self::SUCCESS : self::FAILURE;
    }

    private function createAccount(string $label, string $balance): Account
    {
        $user = User::create([
            'name' => "Benchmark {$label}",
            'email' => 'benchmark-'.Str::uuid().'@example.test',
            'password' => Str::random(48),
        ]);

        return $user->accounts()->create([
            'balance' => $balance,
            'opening_balance' => $balance,
            'currency' => 'USD',
            'is_active' => true,
        ]);
    }

    private function measure(int $requests, Closure $request): array
    {
        $latencies = [];
        $errors = 0;
        $started = hrtime(true);
        for ($index = 0; $index < $requests; $index++) {
            $before = hrtime(true);
            try {
                $request();
            } catch (Throwable $error) {
                if ($errors === 0) {
                    $this->warn('First benchmark error: '.$error::class);
                }
                $errors++;
            }
            $latencies[] = (hrtime(true) - $before) / 1_000_000;
        }

        $elapsed = (hrtime(true) - $started) / 1_000_000_000;
        sort($latencies, SORT_NUMERIC);

        return [
            'requests' => $requests,
            'success_per_second' => number_format(($requests - $errors) / $elapsed, 2, '.', ''),
            'p95_ms' => number_format($latencies[(int) ceil(0.95 * $requests) - 1], 3, '.', ''),
            'errors' => $errors,
            'error_rate' => number_format(100 * $errors / $requests, 2, '.', '').'%',
        ];
    }
}
