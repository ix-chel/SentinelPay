<?php

namespace App\Services;

use App\Jobs\TransactionNotificationJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class TransactionNotificationOutbox
{
    private const TABLE = 'transaction_notification_outbox';

    private const DIRECT_DRIVERS = ['sync', 'database', 'rabbitmq', 'redis', 'sqs', 'beanstalkd'];

    public function record(string $transactionId): void
    {
        DB::table(self::TABLE)->insert([
            'transaction_id' => $transactionId,
            'available_at' => now(),
        ]);
    }

    /** Returns null when no event is ready, false when publishing fails, and true on success. */
    public function publishNext(): ?bool
    {
        return DB::transaction(function (): ?bool {
            $event = DB::table(self::TABLE)
                ->whereNull('published_at')
                ->where('available_at', '<=', now())
                ->orderBy('available_at')
                ->orderBy('transaction_id')
                ->lock('FOR UPDATE SKIP LOCKED')
                ->first();

            if (! $event) {
                return null;
            }

            $row = DB::table(self::TABLE)->where('transaction_id', $event->transaction_id);
            $attempt = $event->attempts + 1;
            $connection = config('queue.default');

            try {
                if (! in_array(config("queue.connections.{$connection}.driver"), self::DIRECT_DRIVERS, true)) {
                    throw new RuntimeException('The outbox requires a direct queue driver.');
                }
                // A savepoint lets the relay record backoff after a failed database queue insert.
                DB::transaction(function () use ($event, $connection): void {
                    $job = (new TransactionNotificationJob($event->transaction_id))
                        ->onConnection($connection)
                        ->beforeCommit();
                    $result = Bus::dispatch($job);
                    if ($result === false || $result === null) {
                        throw new RuntimeException('The queue driver returned no publication result.');
                    }
                });
            } catch (Throwable $error) {
                $row->update([
                    'attempts' => $attempt,
                    'available_at' => now()->addSeconds(30 * (2 ** min($attempt - 1, 4))),
                ]);

                Log::warning('[Outbox] Transfer notification publish failed.', [
                    'transaction_id' => $event->transaction_id,
                    'attempt' => $attempt,
                    'queue_connection' => $connection,
                    'exception' => $error::class,
                ]);

                return false;
            }

            $row->update(['attempts' => $attempt, 'published_at' => now()]);

            return true;
        });
    }
}
