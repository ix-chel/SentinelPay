<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

describe('Phase 6 — Supabase Security Hardening & RLS Isolation', function () {
    it('enforces Row Level Security (RLS) on all sensitive application tables', function () {
        $requiredTables = [
            'users',
            'accounts',
            'transactions',
            'ledgers',
            'personal_access_tokens',
            'api_clients',
            'transaction_notification_outbox',
        ];

        $results = DB::select("
            SELECT tablename, rowsecurity
            FROM pg_tables
            WHERE schemaname = 'public'
              AND tablename IN ('" . implode("','", $requiredTables) . "')
        ");

        $tableStatus = [];
        foreach ($results as $row) {
            $tableStatus[$row->tablename] = (bool) $row->rowsecurity;
        }

        foreach ($requiredTables as $table) {
            expect($tableStatus)->toHaveKey($table)
                ->and($tableStatus[$table])->toBeTrue("Table {$table} must have Row Level Security (RLS) enabled.");
        }
    });

    it('hardens search_path on database functions to prevent search path hijacking', function () {
        $functions = DB::select("
            SELECT proname, proconfig
            FROM pg_proc
            JOIN pg_namespace n ON pg_proc.pronamespace = n.oid
            WHERE n.nspname = 'public'
              AND proname = 'prevent_ledger_mutation'
        ");

        expect($functions)->not->toBeEmpty('prevent_ledger_mutation function must exist in public schema.');

        $config = $functions[0]->proconfig ?? null;
        expect($config)->not->toBeNull('Function must have proconfig (search_path) set explicitly.');

        $configString = is_array($config) ? implode(',', $config) : (string) $config;
        expect($configString)->toContain('search_path=public, pg_temp');
    });

    it('enforces default deny for unprivileged roles without explicit RLS policies', function () {
        // Create a temporary unprivileged role to simulate an unauthenticated caller / anon PostgREST connection
        $testRole = 'sentinel_untrusted_' . bin2hex(random_bytes(4));

        try {
            DB::statement("CREATE ROLE {$testRole} WITH LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE");
            DB::statement("GRANT USAGE ON SCHEMA public TO {$testRole}");
            DB::statement("GRANT SELECT ON accounts TO {$testRole}");

            // Seed an account via privileged connection
            $account = \App\Models\Account::factory()->create(['balance' => 500.00]);

            // Query as the unprivileged role under RLS
            // With RLS enabled and NO policies granting access, SELECT should return 0 rows
            DB::statement("SET ROLE {$testRole}");
            $accessibleRows = DB::select("SELECT id, balance FROM accounts WHERE id = ?", [$account->id]);
            DB::statement("RESET ROLE");

            expect($accessibleRows)->toBeEmpty(
                'Unprivileged role without RLS policy must not be able to read any account rows (default deny under RLS).'
            );
        } finally {
            try {
                DB::statement("RESET ROLE");
            } catch (\Throwable $e) {}
            try {
                DB::statement("REVOKE ALL ON accounts FROM {$testRole}");
                DB::statement("REVOKE ALL ON SCHEMA public FROM {$testRole}");
                DB::statement("DROP ROLE IF EXISTS {$testRole}");
            } catch (\Throwable $e) {}
        }
    });
});
