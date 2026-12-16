<?php

namespace App\Jobs;

use App\Models\Transaction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Dispatched after every successful transfer to notify both parties.
 *
 * In production this job would:
 *  - Send an email receipt to the sender
 *  - Send a credit notification to the receiver
 *  - POST to any registered webhooks
 *  - Publish an event to a downstream analytics pipeline
 *
 * Security & Data Minimization:
 *  - Raw customer email addresses are masked/redacted.
 *  - Account balances are excluded from routine operational logs.
 *  - Structured logs attach correlation_id and transaction_id for distributed tracing.
 */
class TransactionNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Number of times the job may be attempted before being marked failed.
     */
    public int $tries = 3;

    /**
     * Seconds to wait before retrying a failed attempt.
     */
    public int $backoff = 10;

    /**
     * @param string $transactionId  The UUID of the completed Transaction record.
     */
    public function __construct(public readonly string $transactionId)
    {
    }

    /**
     * Execute the notification job.
     */
    public function handle(): void
    {
        $transaction = Transaction::with([
            'sender.user',
            'receiver.user',
        ])->find($this->transactionId);

        if (! $transaction) {
            Log::warning('TransactionNotificationJob: transaction not found, skipping.', [
                'transaction_id' => $this->transactionId,
            ]);
            return;
        }

        $correlationId = $transaction->idempotency_key ?? $transaction->id;
        $senderEmail   = $this->maskEmail($transaction->sender?->user?->email);
        $receiverEmail = $this->maskEmail($transaction->receiver?->user?->email);

        // ── Sender receipt dispatch log (Data-minimized) ──────────────────────
        Log::info('[Notification] Transfer debit receipt dispatched to sender.', [
            'transaction_id'  => $transaction->id,
            'correlation_id'  => $correlationId,
            'sender_account'  => $transaction->sender_id,
            'masked_recipient'=> $senderEmail,
            'channel'         => 'email_receipt',
            'currency'        => $transaction->currency,
        ]);

        // ── Receiver credit alert dispatch log (Data-minimized) ───────────────
        Log::info('[Notification] Incoming credit alert dispatched to receiver.', [
            'transaction_id'  => $transaction->id,
            'correlation_id'  => $correlationId,
            'receiver_account'=> $transaction->receiver_id,
            'masked_recipient'=> $receiverEmail,
            'channel'         => 'credit_alert',
            'currency'        => $transaction->currency,
        ]);
    }

    /**
     * Handle a job that has exceeded its maximum number of attempts.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('[Notification] TransactionNotificationJob permanently failed.', [
            'transaction_id' => $this->transactionId,
            'error'          => $exception->getMessage(),
        ]);
    }

    /**
     * Mask an email address to protect customer PII in log aggregators.
     * E.g., "alice@sentinelpay.io" -> "a***e@sentinelpay.io"
     */
    private function maskEmail(?string $email): string
    {
        if (empty($email) || ! str_contains($email, '@')) {
            return '[redacted]';
        }

        [$localPart, $domain] = explode('@', $email, 2);
        $length = strlen($localPart);

        if ($length <= 2) {
            $maskedLocal = substr($localPart, 0, 1) . '***';
        } else {
            $maskedLocal = substr($localPart, 0, 1) . '***' . substr($localPart, -1);
        }

        return $maskedLocal . '@' . $domain;
    }
}
