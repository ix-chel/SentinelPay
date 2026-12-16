<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Hardens Supabase/PostgreSQL database against unauthorized direct Data API (PostgREST) access.
     * 1. Enables Row Level Security (RLS) on all financial and identity tables.
     * 2. Revokes public schema access from Supabase 'anon' and 'authenticated' roles if present.
     * 3. Hardens search_path on database functions.
     */
    public function up(): void
    {
        $tables = [
            'users',
            'accounts',
            'transactions',
            'ledgers',
            'personal_access_tokens',
            'api_clients',
        ];

        // 1. Enable Row Level Security (RLS) on all application tables
        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;");
            }
        }

        // 2. Harden trigger function search_path
        DB::statement("
            CREATE OR REPLACE FUNCTION prevent_ledger_mutation()
            RETURNS TRIGGER AS \$\$
            BEGIN
                RAISE EXCEPTION 'Ledger is append-only. UPDATE and DELETE operations are not permitted.';
            END;
            \$\$ LANGUAGE plpgsql
            SET search_path = public, pg_temp;
        ");

        // 3. Conditionally revoke public schema grants from Supabase anon and authenticated roles
        DB::statement("
            DO \$\$
            BEGIN
                -- Revoke privileges from anon role if present
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') THEN
                    REVOKE ALL ON ALL TABLES IN SCHEMA public FROM anon;
                    REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM anon;
                    REVOKE ALL ON ALL ROUTINES IN SCHEMA public FROM anon;
                    ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM anon;
                    ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM anon;
                    ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON ROUTINES FROM anon;
                END IF;

                -- Revoke privileges from authenticated role if present
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
                    REVOKE ALL ON ALL TABLES IN SCHEMA public FROM authenticated;
                    REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM authenticated;
                    REVOKE ALL ON ALL ROUTINES IN SCHEMA public FROM authenticated;
                    ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM authenticated;
                    ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM authenticated;
                    ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON ROUTINES FROM authenticated;
                END IF;
            END
            \$\$;
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tables = [
            'users',
            'accounts',
            'transactions',
            'ledgers',
            'personal_access_tokens',
            'api_clients',
        ];

        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY;");
            }
        }
    }
};
