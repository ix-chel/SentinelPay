<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->decimal('opening_balance', 20, 2)->nullable()->default(0.00)->after('user_id');
        });

        // Safe backfill for any existing accounts to establish the ledger baseline
        $accounts = DB::table('accounts')->get();
        foreach ($accounts as $acc) {
            $sums = DB::table('ledgers')
                ->where('account_id', $acc->id)
                ->selectRaw("
                    SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as total_credits,
                    SUM(CASE WHEN type = 'debit'  THEN amount ELSE 0 END) as total_debits
                ")
                ->first();

            $credits = (string) ($sums->total_credits ?? '0');
            $debits  = (string) ($sums->total_debits ?? '0');
            $net = bcsub($credits, $debits, 2);
            $opening = bcsub((string) $acc->balance, $net, 2);

            DB::table('accounts')
                ->where('id', $acc->id)
                ->update(['opening_balance' => $opening]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('opening_balance');
        });
    }
};
