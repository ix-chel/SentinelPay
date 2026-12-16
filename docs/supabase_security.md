# SentinelPay 2.0 — Supabase Security & Hardening Architecture

## 1. Executive Security Boundary

SentinelPay 2.0 uses **Laravel as the authoritative, sole trusted access layer** for all financial and ledger operations. Client applications (such as web frontends, mobile clients, and third-party integrations) **never** establish direct connections to the database or to Supabase client APIs (PostgREST, Supabase Realtime, or Supabase Storage).

```
+-------------------------------------------------------------+
|                     Client Tier                             |
|  - Web Browser (Vanilla JS / Blade)                         |
|  - M2M Partner API Clients                                  |
+------------------------------+------------------------------+
                               |
                               | HTTPS /api/v1/*
                               | (Bearer Token or HMAC-SHA256)
                               v
+-------------------------------------------------------------+
|                SentinelPay Application Tier                 |
|  - Laravel 12 API Kernel                                    |
|  - Dual-Channel Auth (Sanctum + M2M HMAC)                   |
|  - TransferService (Pessimistic Row Locks & Idempotency)    |
|  - AuditLedgerCommand (Verified Baseline Reconciler)        |
+------------------------------+------------------------------+
                               |
                               | PostgreSQL TLS Connection (Port 5432 / 6543)
                               | Dedicated DB User (postgres / sentinelpay_app)
                               v
+-------------------------------------------------------------+
|                   Data Tier (Supabase)                      |
|  - Schema: public                                           |
|  - Row Level Security (RLS): ENABLED ON ALL TABLES          |
|  - Roles 'anon' and 'authenticated': PRIVILEGES REVOKED     |
|  - Immutable Ledger Triggers & Search-Path Hardened         |
+-------------------------------------------------------------+
```

---

## 2. Threat Analysis: PostgREST & Supabase Default Role Grants

### Default Supabase Risk Profile
When PostgreSQL is provisioned via Supabase:
1. Supabase automatically generates a public REST API powered by **PostgREST** exposing the `public` schema.
2. Two PostgreSQL roles are automatically created:
   * `anon`: Used for unauthenticated requests with the public Supabase Anonymous JWT key.
   * `authenticated`: Used for authenticated users logged in through Supabase Auth (GoTrue).
3. If tables are created in the `public` schema without Row Level Security (RLS) enabled or without revoking default grants:
   * Any client holding the public Supabase API URL and `anon` key could bypass Laravel business logic and query `accounts`, `transactions`, or `ledgers` directly over HTTPS.
   * Attackers could attempt unauthorized state inspection or balance modifications.

### SentinelPay Mitigation Strategy
Because SentinelPay **does not use Supabase Auth or direct PostgREST client queries**, defense-in-depth requires:
1. **Enabling Row Level Security (RLS)** on all financial, authentication, and identity tables.
2. **Explicit Deny-All Behavior**: In PostgreSQL, enabling RLS on a table without creating permissive policies results in an automatic **RESTRICTIVE DEFAULT-DENY** for all non-superuser / non-bypassrls roles.
3. **Revoking All Public Schema Privileges**: Explicitly revoking `ALL` privileges on tables, sequences, and routines from `anon` and `authenticated` roles, including altering default privileges for future objects.
4. **Search-Path Hardening**: Specifying `SET search_path = public, pg_temp;` on PostgreSQL functions (`prevent_ledger_mutation`) to neutralize search-path injection vulnerabilities.

---

## 3. Database Migration Implementation

Migration [`2026_09_25_085000_harden_supabase_rls_and_grants.php`](file:///c:/Users/USER/Documents/ALL-HEAVY-PROJECT-CODE/SentinelPay/database/migrations/2026_09_25_085000_harden_supabase_rls_and_grants.php) applies the following hardening:

### A. RLS Activation
```sql
ALTER TABLE users ENABLE ROW LEVEL SECURITY;
ALTER TABLE accounts ENABLE ROW LEVEL SECURITY;
ALTER TABLE transactions ENABLE ROW LEVEL SECURITY;
ALTER TABLE ledgers ENABLE ROW LEVEL SECURITY;
ALTER TABLE personal_access_tokens ENABLE ROW LEVEL SECURITY;
ALTER TABLE api_clients ENABLE ROW LEVEL SECURITY;
```

### B. Function Search-Path Hardening
```sql
CREATE OR REPLACE FUNCTION prevent_ledger_mutation()
RETURNS TRIGGER AS $$
BEGIN
    RAISE EXCEPTION 'Ledger is append-only. UPDATE and DELETE operations are not permitted.';
END;
$$ LANGUAGE plpgsql
SET search_path = public, pg_temp;
```

### C. Grant Revocation from Supabase Roles
```sql
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') THEN
        REVOKE ALL ON ALL TABLES IN SCHEMA public FROM anon;
        REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM anon;
        REVOKE ALL ON ALL ROUTINES IN SCHEMA public FROM anon;
        ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM anon;
        ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM anon;
        ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON ROUTINES FROM anon;
    END IF;

    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
        REVOKE ALL ON ALL TABLES IN SCHEMA public FROM authenticated;
        REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM authenticated;
        REVOKE ALL ON ALL ROUTINES IN SCHEMA public FROM authenticated;
        ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM authenticated;
        ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM authenticated;
        ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON ROUTINES FROM authenticated;
    END IF;
END
$$;
```

---

## 4. Production Deployment Verification Checklist

Execute these checks against any Supabase staging or production project before opening network traffic.

### Step 1: Verify RLS Status in Database Catalog
Run in the Supabase SQL Editor:
```sql
SELECT
    schemaname,
    tablename,
    rowsecurity AS rls_enabled
FROM pg_tables
WHERE schemaname = 'public'
ORDER BY tablename;
```
**Expected Output**: `rls_enabled` must be `true` (`t`) for all application tables: `accounts`, `api_clients`, `ledgers`, `personal_access_tokens`, `transactions`, `users`.

### Step 2: Verify Absence of Grants on Supabase Public Roles
Run in the Supabase SQL Editor:
```sql
SELECT
    grantee,
    table_name,
    privilege_type
FROM information_schema.role_table_grants
WHERE table_schema = 'public'
  AND grantee IN ('anon', 'authenticated');
```
**Expected Output**: Empty set (0 rows returned). Neither `anon` nor `authenticated` should possess `SELECT`, `INSERT`, `UPDATE`, or `DELETE` grants.

### Step 3: Verify Function Search-Path Configuration
Run in the Supabase SQL Editor:
```sql
SELECT
    p.proname,
    p.prosecdef AS is_security_definer,
    p.proconfig AS configuration
FROM pg_proc p
JOIN pg_namespace n ON p.pronamespace = n.oid
WHERE n.nspname = 'public'
  AND p.proname = 'prevent_ledger_mutation';
```
**Expected Output**: `configuration` contains `{search_path=public, pg_temp}`.

### Step 4: Verify PostgREST Exposure (HTTP Validation)
Attempt an unauthenticated request to the Supabase PostgREST endpoint using `curl`:
```bash
curl -i -X GET "https://<your-project-ref>.supabase.co/rest/v1/accounts?select=*" \
  -H "apikey: <your-anon-key>" \
  -H "Authorization: Bearer <your-anon-key>"
```
**Expected Output**:
* HTTP `401 Unauthorized` or HTTP `403 Forbidden` (or empty JSON array `[]` if PostgREST defaults apply, with 0 rows exposed).

---

## 5. Checks Requiring Authorized Access to Actual Supabase Project

Certain hardening controls cannot be evaluated within a local PostgreSQL test environment and require authorized access to the live Supabase project dashboard:

| # | Check | Dashboard / CLI Location | Mandatory Production Target |
|---|---|---|---|
| 1 | **Disable PostgREST API** | Project Settings -> API -> Data API Settings | Set exposed schema to empty or disable Data API if PostgREST is unused. |
| 2 | **SSL Enforcement** | Project Settings -> Database -> Network Restrictions | Require SSL (`sslmode=require` or `verify-full`). |
| 3 | **Supavisor / PgBouncer Pooling** | Project Settings -> Database -> Connection string | Use Transaction Pooling mode on port 6543 for web concurrency. |
| 4 | **Credential Isolation** | Environment Configuration | Ensure `SUPABASE_SERVICE_ROLE_KEY` is NEVER placed in client-side code, `.env.example`, or browser bundles. |
| 5 | **Database Linters** | Database -> Advisors / Linters | Confirm zero security warnings for unindexed foreign keys or unsecured RLS tables. |

---

## 6. Local Validation Tests

Automated regression coverage for Phase 6 is implemented in:
[`tests/Feature/SupabaseSecurityHardeningTest.php`](file:///c:/Users/USER/Documents/ALL-HEAVY-PROJECT-CODE/SentinelPay/tests/Feature/SupabaseSecurityHardeningTest.php)

* `it enforces Row Level Security (RLS) on all sensitive application tables`: Confirms `pg_tables.rowsecurity = true` for all 6 tables.
* `it hardens search_path on database functions to prevent search path hijacking`: Confirms `proconfig` on `prevent_ledger_mutation`.
* `it enforces default deny for unprivileged roles without explicit RLS policies`: Demonstrates that an unprivileged role granted table SELECT cannot read rows when RLS default deny is active.
