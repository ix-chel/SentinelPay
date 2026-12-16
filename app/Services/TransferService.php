<?php

namespace App\Services;

use App\Exceptions\AccountInactiveException;
use App\Exceptions\AccountNotFoundException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientFundsException;
use App\Models\Account;
use App\Models\Ledger;
use App\Models\Transaction;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class TransferService
{
    /**
     * Cache TTL for idempotency keys (24 hours).
     */
    private const IDEMPOTENCY_TTL_SECONDS = 86400;

    public function __construct(private readonly TransactionNotificationOutbox $notificationOutbox)
    {
    }

    /**
     * Execute a funds transfer with:
     *  1. PostgreSQL-backed idempotency verification (Cache acceleration + DB uniqueness)
     *  2. PostgreSQL pessimistic locking (eliminates race conditions / overdrafts)
     *  3. Append-only ledger entries (immutable audit trail)
     *  4. Durable notification outbox written with the ledger
     *
     * @throws \App\Exceptions\InsufficientFundsException
     * @throws \App\Exceptions\AccountInactiveException
     * @throws \App\Exceptions\AccountNotFoundException
     * @throws \InvalidArgumentException
     */
    public function transfer(
        string $senderAccountId,
        string $receiverAccountId,
        string $amount,
        string $currency,
        string $idempotencyKey,
        ?string $signature = null,
    ): Transaction {
        // ──────────────────────────────────────────────────────────────────────
        // Step 1: Idempotency Check (Fast-path Cache + PostgreSQL Source of Truth)
        //
        // Invariant: same idempotency key → same transaction → never double-charge.
        // PostgreSQL's unique constraint on `idempotency_key` is the authoritative
        // source of truth. The cache layer (Redis in cluster, file/array locally)
        // serves purely as an acceleration read-path.
        // ──────────────────────────────────────────────────────────────────────
        $payloadHash = $this->calculatePayloadFingerprint(
            $senderAccountId,
            $receiverAccountId,
            $amount,
            $currency,
        );

        $cacheKey = "idempotency:{$idempotencyKey}";

        $cachedTransactionId = $this->useIdempotencyCache('read', fn () => Cache::get($cacheKey));

        if (is_string($cachedTransactionId) && Str::isUuid($cachedTransactionId)) {
            $transaction = Transaction::whereKey($cachedTransactionId)
                ->where("idempotency_key", $idempotencyKey)
                ->first();

            if ($transaction) {
                $existingHash = $transaction->payload_hash ?? $this->calculatePayloadFingerprint(
                    $transaction->sender_id,
                    $transaction->receiver_id,
                    (string) $transaction->amount,
                    $transaction->currency,
                );

                if ($existingHash !== $payloadHash) {
                    Log::warning(
                        "[Transfer] Idempotency conflict detected in cache — payload mismatch.",
                        [
                            "idempotency_key" => $idempotencyKey,
                            "cached_transaction_id" => $transaction->id,
                        ],
                    );
                    throw new IdempotencyConflictException(
                        "Idempotency key '{$idempotencyKey}' has already been used with a different request payload.",
                    );
                }

                Log::info(
                    "[Transfer] Idempotency cache hit — returning existing transaction.",
                    [
                        "idempotency_key" => $idempotencyKey,
                        "transaction_id" => $cachedTransactionId,
                    ],
                );

                return $transaction;
            }

            Log::warning(
                "[Transfer] Idempotency cache pointed to a missing transaction — checking database.",
                [
                    "idempotency_key" => $idempotencyKey,
                    "cached_id" => $cachedTransactionId,
                ],
            );
            $this->useIdempotencyCache('forget', fn () => Cache::forget($cacheKey));
        }

        // Database source-of-truth check for idempotency
        $existingTransaction = Transaction::where("idempotency_key", $idempotencyKey)->first();
        if ($existingTransaction) {
            $existingHash = $existingTransaction->payload_hash ?? $this->calculatePayloadFingerprint(
                $existingTransaction->sender_id,
                $existingTransaction->receiver_id,
                (string) $existingTransaction->amount,
                $existingTransaction->currency,
            );

            if ($existingHash !== $payloadHash) {
                Log::warning(
                    "[Transfer] Idempotency conflict detected in database — payload mismatch.",
                    [
                        "idempotency_key" => $idempotencyKey,
                        "transaction_id" => $existingTransaction->id,
                    ],
                );
                throw new IdempotencyConflictException(
                    "Idempotency key '{$idempotencyKey}' has already been used with a different request payload.",
                );
            }

            Log::info(
                "[Transfer] PostgreSQL idempotency hit — returning existing transaction.",
                [
                    "idempotency_key" => $idempotencyKey,
                    "transaction_id" => $existingTransaction->id,
                ],
            );
            $this->rememberTransaction($cacheKey, $existingTransaction->id);
            return $existingTransaction;
        }

        // ──────────────────────────────────────────────────────────────────────
        // Step 2: Pessimistic Locking inside a DB Transaction
        //
        // TOCTOU note: two requests with the same idempotency_key can both miss
        // the Redis cache above if they arrive simultaneously before either has
        // committed. The UniqueConstraintViolationException catch block below
        // handles this race by re-fetching the winner's committed record instead
        // of surfacing a 500 to the client.
        // ──────────────────────────────────────────────────────────────────────
        try {
            $transaction = DB::transaction(function () use (
                $senderAccountId,
                $receiverAccountId,
                $amount,
                $currency,
                $idempotencyKey,
                $signature,
                $payloadHash,
            ): Transaction {
                // Acquire the account locks in UUID order for both transfer directions.
                $accounts = Account::whereIn("id", [$senderAccountId, $receiverAccountId])
                    ->orderBy("id")
                    ->lockForUpdate()
                    ->get()
                    ->keyBy("id");

                $sender = $accounts->get($senderAccountId);
                $receiver = $accounts->get($receiverAccountId);

                // ── Validate accounts ──────────────────────────────────────
                if (!$sender || !$receiver) {
                    throw new AccountNotFoundException(
                        "One or more accounts not found.",
                    );
                }

                if (!$sender->is_active || !$receiver->is_active) {
                    throw new AccountInactiveException(
                        "One or more accounts are inactive.",
                    );
                }

                // ── Validate currency match ────────────────────────────────
                if (
                    $sender->currency !== $currency ||
                    $receiver->currency !== $currency
                ) {
                    throw new \InvalidArgumentException(
                        "Currency mismatch. Account currency must be {$currency}.",
                    );
                }

                // ── Validate sufficient funds ──────────────────────────────
                $amountDecimal = bcadd($amount, "0", 2);

                if (bccomp($sender->balance, $amountDecimal, 2) < 0) {
                    throw new InsufficientFundsException(
                        "Insufficient funds. Available: {$sender->balance}, Requested: {$amountDecimal}",
                    );
                }

                // ── Create Transaction record ──────────────────────────────
                // The initial status is visible only within this database transaction.
                $transaction = Transaction::create([
                    "idempotency_key" => $idempotencyKey,
                    "payload_hash" => $payloadHash,
                    "sender_id" => $senderAccountId,
                    "receiver_id" => $receiverAccountId,
                    "amount" => $amountDecimal,
                    "status" => Transaction::STATUS_PROCESSING,
                    "currency" => $currency,
                    "signature" => $signature,
                ]);

                // ── Debit sender ───────────────────────────────────────────
                $newSenderBalance = bcsub($sender->balance, $amountDecimal, 2);
                $sender->balance = $newSenderBalance;
                $sender->save();

                Ledger::create([
                    "account_id" => $sender->id,
                    "transaction_id" => $transaction->id,
                    "type" => Ledger::TYPE_DEBIT,
                    "amount" => $amountDecimal,
                    "balance_after" => $newSenderBalance,
                ]);

                // ── Credit receiver ────────────────────────────────────────
                $newReceiverBalance = bcadd(
                    $receiver->balance,
                    $amountDecimal,
                    2,
                );
                $receiver->balance = $newReceiverBalance;
                $receiver->save();

                Ledger::create([
                    "account_id" => $receiver->id,
                    "transaction_id" => $transaction->id,
                    "type" => Ledger::TYPE_CREDIT,
                    "amount" => $amountDecimal,
                    "balance_after" => $newReceiverBalance,
                ]);

                // ── Mark transaction completed ─────────────────────────────
                $transaction->status = Transaction::STATUS_COMPLETED;
                $transaction->save();
                $this->notificationOutbox->record($transaction->id);

                Log::info(
                    "[Transfer] Transfer completed successfully inside DB transaction.",
                    [
                        "transaction_id"  => $transaction->id,
                        "correlation_id"  => $idempotencyKey,
                        "idempotency_key" => $idempotencyKey,
                        "currency"        => $currency,
                        "sender_id"       => $senderAccountId,
                        "receiver_id"     => $receiverAccountId,
                    ],
                );

                return $transaction;
            });
        } catch (UniqueConstraintViolationException $e) {
            // ── TOCTOU resolution ──────────────────────────────────────────
            //
            // Two concurrent requests both missed the Redis cache above and
            // both attempted to INSERT a Transaction row with the same
            // idempotency_key. PostgreSQL's UNIQUE constraint let exactly one
            // commit; the other raised this exception.
            //
            // Instead of propagating a 500, we re-fetch the winner's committed
            // record and behave as if we had found it in the cache from the start.
            Log::info(
                "[Transfer] TOCTOU idempotency race detected — re-fetching committed transaction.",
                [
                    "idempotency_key" => $idempotencyKey,
                ],
            );

            $transaction = Transaction::where(
                "idempotency_key",
                $idempotencyKey,
            )->first();
            if (! $transaction) {
                throw $e;
            }

            $existingHash = $transaction->payload_hash ?? $this->calculatePayloadFingerprint(
                $transaction->sender_id,
                $transaction->receiver_id,
                (string) $transaction->amount,
                $transaction->currency,
            );

            if ($existingHash !== $payloadHash) {
                Log::warning(
                    "[Transfer] Idempotency conflict detected in TOCTOU race — payload mismatch.",
                    [
                        "idempotency_key" => $idempotencyKey,
                        "transaction_id" => $transaction->id,
                    ],
                );
                throw new IdempotencyConflictException(
                    "Idempotency key '{$idempotencyKey}' has already been used with a different request payload.",
                );
            }
        }

        $this->rememberTransaction($cacheKey, $transaction->id);

        return $transaction;
    }

    private function rememberTransaction(string $cacheKey, string $transactionId): void
    {
        $write = fn () => $this->useIdempotencyCache(
            'write',
            fn () => Cache::put($cacheKey, $transactionId, self::IDEMPOTENCY_TTL_SECONDS),
        );

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($write);

            return;
        }

        $write();
    }

    private function useIdempotencyCache(string $operation, Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $error) {
            Log::warning('[Transfer] Idempotency cache unavailable. PostgreSQL remains authoritative.', [
                'operation' => $operation,
                'exception' => $error::class,
            ]);

            return null;
        }
    }

    /**
     * Compute a deterministic SHA-256 fingerprint for financially relevant transfer parameters.
     *
     * Canonicalization rules:
     * - amount: normalized to 2 decimal places using bcadd($amount, '0', 2)
     * - currency: uppercase and trimmed
     * - sender_id and receiver_id: string UUIDs
     * - keys sorted alphabetically to guarantee stable JSON representation
     */
    public function calculatePayloadFingerprint(
        string $senderAccountId,
        string $receiverAccountId,
        string $amount,
        string $currency,
    ): string {
        $normalizedAmount = bcadd($amount, "0", 2);
        $normalizedCurrency = strtoupper(trim($currency));

        $payload = [
            "amount" => $normalizedAmount,
            "currency" => $normalizedCurrency,
            "receiver_id" => $receiverAccountId,
            "sender_id" => $senderAccountId,
        ];
        ksort($payload);

        $canonicalString = json_encode($payload, JSON_THROW_ON_ERROR);

        return hash("sha256", $canonicalString);
    }
}
