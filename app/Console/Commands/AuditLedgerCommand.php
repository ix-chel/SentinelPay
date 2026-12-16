<?php

namespace App\Console\Commands;

use App\Models\Account;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Audit command to verify ledger integrity against account balances.
 *
 * The ledger is the immutable source of truth when combined with the account's
 * verified opening baseline:
 *    expected_balance = opening_balance + sum(credits) - sum(debits)
 *
 * Discrepancies are flagged when current account.balance differs from expected_balance.
 *
 * Safety Invariants:
 *  - An account with a valid opening balance is NEVER reset to zero.
 *  - Accounts with missing/incomplete baseline history cannot be automatically overwritten.
 *  - Reconciled balance must satisfy balance >= 0 at all times.
 *
 * Usage:
 *   php artisan audit:ledger                        — read-only audit
 *   php artisan audit:ledger --account=<uuid>       — audit one account
 *   php artisan audit:ledger --fix                  — audit + safely reconcile drifted balances
 *   php artisan audit:ledger --fix --force          — same, skip confirmation prompt
 */
class AuditLedgerCommand extends Command
{
    protected $signature = 'audit:ledger
                            {--account= : Audit a specific account by UUID}
                            {--fix      : Safely reconcile drifted account balances where a verified baseline exists}
                            {--force    : Skip the confirmation prompt when --fix is used}';

    protected $description = 'Verify that ledger entries and verified baselines match each account\'s current balance (financial integrity check)';

    public function handle(): int
    {
        $this->info("╔══════════════════════════════════════════════╗");
        $this->info("║          SentinelPay Ledger Audit            ║");
        $this->info("╚══════════════════════════════════════════════╝");
        $this->newLine();

        $query = Account::query();

        if ($accountId = $this->option("account")) {
            $query->where("id", $accountId);
        }

        $accounts = $query->get();

        if ($accounts->isEmpty()) {
            $this->warn("No accounts found to audit.");
            return self::FAILURE;
        }

        $this->info(sprintf("Auditing %d account(s)...", $accounts->count()));
        $this->newLine();

        $passed = 0;
        $failed = 0;
        $discrepancies = [];

        $headers = [
            "Account ID",
            "Current Balance",
            "Opening Baseline",
            "Net Ledger",
            "Expected Balance",
            "Drift",
            "Status",
        ];
        $rows = [];

        foreach ($accounts as $account) {
            // Check if account has a verified opening baseline
            $hasBaseline = $account->opening_balance !== null;
            $openingBal = bcadd((string) ($account->opening_balance ?? "0"), "0", 2);

            // Sum all credits and debits independently for this account
            $ledgerSums = DB::table("ledgers")
                ->where("account_id", $account->id)
                ->selectRaw(
                    "
                    SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as total_credits,
                    SUM(CASE WHEN type = 'debit'  THEN amount ELSE 0 END) as total_debits
                ",
                )
                ->first();

            $totalCredits = bcadd((string) ($ledgerSums->total_credits ?? "0"), "0", 2);
            $totalDebits  = bcadd((string) ($ledgerSums->total_debits ?? "0"), "0", 2);
            $netLedger    = bcsub($totalCredits, $totalDebits, 2);

            $accountBal   = bcadd((string) $account->balance, "0", 2);
            $expectedBal  = bcadd($openingBal, $netLedger, 2);

            $isBalanced = $hasBaseline && bccomp($expectedBal, $accountBal, 2) === 0;

            if ($isBalanced) {
                $passed++;
                $statusLabel = "<fg=green>✓ PASS</>";
            } else {
                $failed++;
                $statusLabel = "<fg=red>✗ FAIL</>";
                $discrepancies[] = [
                    "account_id"       => $account->id,
                    "account_balance"  => $accountBal,
                    "opening_baseline" => $openingBal,
                    "ledger_net"       => $netLedger,
                    "expected_balance" => $expectedBal,
                    "difference"       => bcsub($accountBal, $expectedBal, 2),
                    "has_baseline"     => $hasBaseline,
                ];
            }

            $diffSign = bccomp(bcsub($accountBal, $expectedBal, 2), "0", 2) > 0 ? "+" : "";
            $driftStr = bcsub($accountBal, $expectedBal, 2);

            $rows[] = [
                substr($account->id, 0, 8) . "...",
                $accountBal,
                $openingBal,
                $netLedger,
                $expectedBal,
                $diffSign . $driftStr,
                $statusLabel,
            ];
        }

        $this->table($headers, $rows);
        $this->newLine();

        // Summary
        $this->line(sprintf("<fg=green>Passed: %d</>", $passed));
        $this->line(sprintf("<fg=red>Failed: %d</>", $failed));
        $this->newLine();

        if (empty($discrepancies)) {
            $this->info("✅ All accounts passed financial integrity check. Ledger is consistent.");
            return self::SUCCESS;
        }

        // ── Discrepancies detected ────────────────────────────────────────────
        $this->error("═══ DISCREPANCIES DETECTED ═══");
        $this->newLine();

        foreach ($discrepancies as $d) {
            $sign = bccomp($d["difference"], "0", 2) >= 0 ? "+" : "";
            $this->error(
                sprintf(
                    "Account %s │ balance=%s │ opening=%s │ net_ledger=%s │ expected=%s │ drift=%s%s",
                    $d["account_id"],
                    $d["account_balance"],
                    $d["opening_baseline"],
                    $d["ledger_net"],
                    $d["expected_balance"],
                    $sign,
                    $d["difference"],
                ),
            );
        }

        $this->newLine();

        // ── --fix path ────────────────────────────────────────────────────────
        if (! $this->option("fix")) {
            $this->warn("⚠️  Financial integrity check FAILED. Re-run with --fix to safely reconcile drifted balances.");
            return self::FAILURE;
        }

        $fixable = array_filter($discrepancies, fn ($d) => $d["has_baseline"]);
        $unfixable = array_filter($discrepancies, fn ($d) => ! $d["has_baseline"]);

        if (! empty($unfixable)) {
            $this->error("⚠️  The following account(s) have INCOMPLETE ledger history (missing baseline):");
            foreach ($unfixable as $u) {
                $this->error("   • " . $u["account_id"] . " — automatic fix disabled to prevent balance corruption.");
            }
            $this->newLine();
        }

        if (empty($fixable)) {
            $this->warn("No accounts can be safely reconciled automatically. Manual audit investigation required.");
            return self::FAILURE;
        }

        $this->warn("The verified ledger baseline is the source of truth. The following account balances will be");
        $this->warn("safely reconciled to match their expected balances:");
        $this->newLine();

        foreach ($fixable as $d) {
            $this->line(
                sprintf(
                    "  • <fg=yellow>%s</>  %s  →  <fg=cyan>%s</>  (opening: %s, net ledger: %s)",
                    $d["account_id"],
                    $d["account_balance"],
                    $d["expected_balance"],
                    $d["opening_baseline"],
                    $d["ledger_net"],
                ),
            );
        }

        $this->newLine();

        // Require explicit confirmation unless --force was supplied
        if (
            ! $this->option("force") &&
            ! $this->confirm(
                "Are you sure you want to reconcile these account balances?",
                false,
            )
        ) {
            $this->info("Reconciliation cancelled. No changes were made.");
            return self::FAILURE;
        }

        // ── Apply safe corrections ────────────────────────────────────────────
        $corrected = 0;
        $errors = 0;

        foreach ($fixable as $d) {
            try {
                DB::transaction(function () use ($d) {
                    // Lock the account row exclusively while correcting so no
                    // concurrent transfer can observe a partially-updated balance.
                    $account = Account::where("id", $d["account_id"])
                        ->lockForUpdate()
                        ->firstOrFail();

                    // Baseline must be present
                    if ($account->opening_balance === null) {
                        throw new \RuntimeException("Account {$account->id} has missing opening balance baseline.");
                    }

                    // Re-compute fresh ledger net inside the row lock
                    $ledgerSums = DB::table("ledgers")
                        ->where("account_id", $account->id)
                        ->selectRaw(
                            "
                            SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as total_credits,
                            SUM(CASE WHEN type = 'debit'  THEN amount ELSE 0 END) as total_debits
                        ",
                        )
                        ->first();

                    $totalCredits = bcadd((string) ($ledgerSums->total_credits ?? "0"), "0", 2);
                    $totalDebits  = bcadd((string) ($ledgerSums->total_debits ?? "0"), "0", 2);
                    $freshLedgerNet = bcsub($totalCredits, $totalDebits, 2);

                    $freshExpected = bcadd((string) $account->opening_balance, $freshLedgerNet, 2);

                    // Financial Invariant Gate: balance must never be negative
                    if (bccomp($freshExpected, "0", 2) < 0) {
                        throw new \RuntimeException(
                            "Reconciliation aborted: Target balance ({$freshExpected}) would violate non-negative invariant.",
                        );
                    }

                    // If account self-corrected (e.g. concurrent commit), skip update
                    if (bccomp($freshExpected, bcadd((string) $account->balance, "0", 2), 2) === 0) {
                        return;
                    }

                    $account->balance = $freshExpected;
                    $account->save();
                });

                $this->info(
                    sprintf(
                        "  ✓ Fixed account %s  (balance safely reconciled to %s)",
                        $d["account_id"],
                        $d["expected_balance"],
                    ),
                );

                $corrected++;
            } catch (\Throwable $e) {
                $this->error(
                    sprintf(
                        "  ✗ Failed to fix account %s: %s",
                        $d["account_id"],
                        $e->getMessage(),
                    ),
                );

                $errors++;
            }
        }

        $this->newLine();
        $this->line(sprintf("<fg=green>Corrected: %d</>", $corrected));
        $this->line(sprintf("<fg=red>Errors:    %d</>", $errors));
        $this->newLine();

        if ($errors > 0 || ! empty($unfixable)) {
            $this->warn("⚠️  Some accounts could not be reconciled automatically. Investigate the errors above.");
            return self::FAILURE;
        }

        $this->info("✅ All discrepancies reconciled. Ledger and account balances are now consistent.");
        return self::SUCCESS;
    }
}
