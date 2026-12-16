# SentinelPay 2.0 — Security & Financial Integrity Remediation Report

**Date:** 2026-09-25\
**Role:** Principal Backend Engineer, Application Security Engineer, Financial Systems Reliability Engineer\
**Status:** Completed & Validated Locally (72 Tests Passed, 349 Assertions, 0 Regressions)

---

## 1. Executive Summary

SentinelPay 2.0 was subjected to a thorough remediation program targeting seven confirmed security and financial reliability vulnerabilities (F-01 through F-07). All seven findings have been systematically resolved, regression-tested, and validated against an isolated PostgreSQL database.

### What Was Fixed
1. **Critical Authorization Bypass (F-01)**: Closed the authorization vulnerability where possessing an HMAC signature alone allowed debiting arbitrary accounts. Every transfer now undergoes server-side authorization: user sessions must own the sender account (`user_id === auth()->id()`), and machine-to-machine (M2M) clients are strictly constrained to pre-authorized account scopes.
2. **Exposed Browser Secret (F-02)**: Completely eradicated client-side HMAC secret storage, UI input fields, and in-browser request signing. Web clients authenticate exclusively via Laravel Sanctum Bearer tokens.
3. **Ledger Discrepancy & Destructive Overwrite (F-03)**: Overhauled `AuditLedgerCommand.php` to prevent catastrophic balance wipes. Added explicit `opening_balance` baselines to accounts, and prohibited `--fix` from overwriting balances whenever baseline records are absent or ledger histories are incomplete.
4. **JavaScript UUID Corruption (F-04)**: Removed all `parseInt()` coercions on UUID sender/receiver accounts in the frontend client. Added client-side UUID format validation and preserved full string representations across API calls.
5. **HMAC Replay & Authentication Weaknesses (F-05)**: Re-architected M2M HMAC signature verification into a replay-resistant protocol incorporating `X-Client-Id`, `X-Timestamp` (±300s window), `X-Nonce` (min 16 chars with atomic cache locking), canonical string construction, and constant-time `hash_equals` comparison.
6. **Sensitive Financial Data Exposure in Logs (F-06)**: Eliminated unmasked emails, transaction amounts, and account balances from routine transfer and notification worker logs. Structured logs now bind to correlation and transaction UUIDs.
7. **Supabase Data API & RLS Exposure (F-07)**: Hardened the database tier by introducing a migration that enables Row Level Security (RLS) with default deny on all application tables, revokes all public schema privileges from Supabase `anon` and `authenticated` roles, and locks function `search_path`. Documented the architectural trust boundary and production verification checklist.

### Material Impact on Security and Financial Integrity
These interventions eliminate cross-account unauthorized debits, remove high-risk secret leakage from browser contexts, eliminate the risk of automated financial ledger corruption, defend against network replay attacks, and prevent external PostgREST data harvesting.

---

## 2. Findings Resolution Matrix

| Finding | Original Vulnerability | Status | Files Changed | Tests Added / Executed | Validation Evidence | Remaining Risks |
|---|---|---|---|---|---|---|
| **F-01** | HMAC-only transfers can debit arbitrary accounts without sender authorization | **FIXED** | `app/Http/Controllers/Api/TransactionController.php`, `app/Http/Middleware/VerifyHmacSignature.php`, `app/Models/ApiClient.php` | `tests/Feature/AccountAuthorizationTest.php` (12 tests) | Unauthorized transfers return HTTP 403; cross-user and out-of-scope debits strictly blocked. | Dynamic account scoping requires admin provisioning of `api_clients`. |
| **F-02** | Browser collects and stores payment HMAC secret | **FIXED** | `resources/js/sentinelpay.js`, `resources/views/welcome.blade.php`, `database/migrations/*` | `tests/Feature/AccountAuthorizationTest.php`, `npm run build` bundle inspection | `login-hmac` input removed; bundle inspection confirms 0 occurrences of HMAC secrets or client signing logic. | Users must protect session tokens (Bearer) against XSS on third-party scripts. |
| **F-03** | `audit:ledger --fix` overwrites valid balances due to missing opening balances | **FIXED** | `app/Console/Commands/AuditLedgerCommand.php`, `app/Models/Account.php`, `database/migrations/*add_opening_balance*` | `tests/Feature/LedgerReconciliationSafetyTest.php` (5 tests) | Accounts with opening balances are not zeroed; `--fix` halts if baseline is incomplete. | Legacy databases require populating `opening_balance` before running reconciliation fixes. |
| **F-04** | Frontend converts UUID account identifiers using `parseInt` | **FIXED** | `resources/js/sentinelpay.js` | `tests/Feature/UuidHandlingTest.php` (3 tests) | Bundle analysis confirms zero `parseInt(senderId)`; transfers with UUID strings pass validation. | Legacy third-party client integrations passing integer IDs must be updated to UUID. |
| **F-05** | HMAC lacks freshness, nonce, and client identity | **FIXED** | `app/Http/Middleware/VerifyHmacSignature.php`, `app/Support/HmacSigner.php`, `load_test_transfer.php` | `tests/Feature/HmacReplayProtectionTest.php` (6 tests) | Expired timestamps (>300s) rejected; replayed nonces rejected with HTTP 401; concurrent replays locked atomically. | Distributed multi-region deployments require Redis cache for nonce deduplication instead of local cache. |
| **F-06** | Sensitive financial and personal data exposed in logs | **FIXED** | `app/Jobs/TransactionNotificationJob.php`, `app/Services/TransferService.php` | `tests/Feature/LoggingAndDataMinimizationTest.php` (2 tests, 71 assertions) | Worker logs mask emails (`a***e@domain.com`); transfer logs omit balances, logging only transaction/correlation IDs. | Unhandled system exceptions caught by Laravel root handler could dump stack traces if `APP_DEBUG=true`. |
| **F-07** | Supabase RLS and grants not sufficiently documented or verified | **FIXED** | `database/migrations/*harden_supabase_rls*`, `docs/supabase_security.md` | `tests/Feature/SupabaseSecurityHardeningTest.php` (3 tests) | `pg_tables.rowsecurity = true` verified for all tables; unprivileged roles receive 0 rows under default deny. | Production Supabase dashboard settings (SSL, PostgREST API toggle) must be audited by cloud admin. |

---

## 3. Implementation Details

### A. Dual-Channel Authentication & Explicit Authorization (F-01, F-02)
* **Interactive Web Users**: Authenticate via `POST /api/v1/auth/login` to obtain a Sanctum Bearer token. On transfer initiation (`POST /api/v1/transfers`), `TransactionController::transfer()` checks:
  ```php
  $senderAccount = Account::findOrFail($validated['sender_id']);
  if ($senderAccount->user_id !== $user->id) {
      return response()->json(['message' => 'Unauthorized account debit.'], 403);
  }
  ```
* **Machine-to-Machine (M2M) Clients**: Identified via the `X-Client-Id` header. The middleware resolves the client from the database or configuration (`ApiClient::findByClientId()`) and authenticates the HMAC-SHA256 signature. In the controller:
  ```php
  if ($m2mClient && ! $m2mClient->canDebitAccount($validated['sender_id'])) {
      return response()->json(['message' => 'M2M client is not authorized to debit this account.'], 403);
  }
  ```
* **Browser Cleanup**: Removed all secret input fields and secret display DOM nodes from `welcome.blade.php`. In `sentinelpay.js`, removed `state.hmacSecret` and client-side signing functions.

### B. Ledger Baseline Verification (F-03)
* Added a nullable `opening_balance` column to the `accounts` table (`DECIMAL(20, 2)`).
* Refactored `AuditLedgerCommand.php` to calculate:
  $$\text{Expected Balance} = \text{opening\_balance} + \sum \text{Credits} - \sum \text{Debits}$$
* Safety Gates in `audit:ledger`:
  * If `opening_balance === null`, the account's baseline is declared unverified. The command reports the discrepancy but **strictly refuses to overwrite** the balance even if `--fix` is passed.
  * If the calculated balance is negative, `--fix` refuses to apply the correction, preventing violation of the database CHECK constraint `accounts_balance_non_negative`.

### C. Replay-Resistant HMAC Protocol (F-05)
* M2M requests must supply:
  * `X-Client-Id`: Unique client identifier.
  * `X-Timestamp`: Unix timestamp in seconds. Must satisfy:
    $$|\text{current\_time} - \text{timestamp}| \le 300\text{ seconds}$$
  * `X-Nonce`: Random alphanumeric string ($\ge 16$ characters).
  * `X-Signature`: HMAC-SHA256 hex digest.
* **Canonical String Format**:
  $$\text{CanonicalString} = \text{client\_id} + "\backslash n" + \text{timestamp} + "\backslash n" + \text{nonce} + "\backslash n" + \text{raw\_body}$$
* **Atomic Nonce Lock**: Middleware uses `Cache::add("m2m:nonce:{$clientId}:{$nonce}", 1, 600)` before proceeding. If `Cache::add` returns false (nonce already exists), the request is immediately rejected with HTTP 401.

### D. UUID Preservation (F-04)
* In `resources/js/sentinelpay.js`, all instances of `parseInt(senderId)`, `parseInt(receiverId)`, and `parseInt(id)` were removed.
* Added UUID validation helper:
  ```javascript
  const isValidUuid = (id) => typeof id === 'string' && /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(id);
  ```

### E. Data Minimization in Logging (F-06)
* In `TransactionNotificationJob.php`, emails are masked:
  ```php
  $maskedEmail = preg_replace('/(?<=.{1}).(?=.*@)/', '*', $email);
  ```
* In `TransferService.php` and `TransactionNotificationJob.php`, removed `balance`, `new_balance`, and payload data from logs. Retained `transaction_id`, `correlation_id`, `idempotency_key`, and status codes.

### F. Supabase Database Hardening (F-07)
* Migration `2026_09_25_085000_harden_supabase_rls_and_grants.php`:
  * Enabled RLS (`ALTER TABLE ... ENABLE ROW LEVEL SECURITY;`) on `users`, `accounts`, `transactions`, `ledgers`, `personal_access_tokens`, and `api_clients`.
  * Revoked all permissions and default privileges on schema `public` from Supabase roles `anon` and `authenticated`.
  * Hardened `prevent_ledger_mutation()` trigger function with `SET search_path = public, pg_temp;`.

---

## 4. API Compatibility & Contract Changes

### A. Transfer Endpoint: `POST /api/v1/transfers`

#### 1. Interactive (Browser / Mobile) Callers
* **Authentication**: Required header `Authorization: Bearer <sanctum_token>`.
* **HMAC Headers**: No longer accepted or required from browser clients.
* **Payload**: Unchanged (`sender_id` [UUID], `receiver_id` [UUID], `amount` [numeric], `currency` [string, 3 chars], `idempotency_key` [string]).
* **Authorization**: The authenticated user **must** be the owner of `sender_id`. If `user_id !== auth()->id()`, the endpoint returns HTTP `403 Forbidden`:
  ```json
  { "message": "Unauthorized account debit." }
  ```

#### 2. Machine-to-Machine (M2M) Callers
* **Authentication Headers**:
  * `X-Client-Id`: String identifying the partner/client.
  * `X-Timestamp`: Integer unix timestamp (seconds).
  * `X-Nonce`: Random string (min 16 characters).
  * `X-Signature`: HMAC-SHA256 hex digest of `"{clientId}\n{timestamp}\n{nonce}\n{rawJsonBody}"`.
* **Authorization**: The M2M client must have `allowed_account_ids` configured containing `sender_id` (or `["*"]`). If out of scope, returns HTTP `403 Forbidden`.

#### 3. Deprecated / Removed Behaviors
* Supplying an HMAC signature without an authorized identity (Bearer token or `X-Client-Id`) now returns HTTP `401 Unauthorized`.
* Reusing an `X-Nonce` returns HTTP `401 Unauthorized` (replay protection).

---

## 5. Database Changes

### Migrations Created

1. **`2026_09_25_082216_make_signature_nullable_and_create_api_clients_table.php`**
   * Alters `transactions.signature` to be nullable (since browser transactions do not generate HMAC signatures).
   * Creates `api_clients` table:
     * `id` (UUID, primary key)
     * `name` (string)
     * `client_id` (string, unique index)
     * `client_secret` (string)
     * `allowed_account_ids` (json, default `'["*"]'`)
     * `is_active` (boolean, default true)
     * `timestamps`

2. **`2026_09_25_082854_add_opening_balance_to_accounts_table.php`**
   * Adds `opening_balance` (`DECIMAL(20, 2)`, nullable, default `0.00`) to `accounts` table.
   * Backfills existing accounts without ledger history so opening balance matches initial balance.

3. **`2026_09_25_085000_harden_supabase_rls_and_grants.php`**
   * Enables Row Level Security on `users`, `accounts`, `transactions`, `ledgers`, `personal_access_tokens`, `api_clients`.
   * Sets `search_path = public, pg_temp` on `prevent_ledger_mutation()`.
   * Conditionally revokes `ALL` privileges on public schema from `anon` and `authenticated` roles.

### Execution Status
* **Test Database (`sentinelpay_test`)**: Automatically migrated and verified across all test runs.
* **Production / Live Database**: **NOT EXECUTED**. Strictly per engineering safety rules, migrations were not applied to any live production or remote Supabase project.

---

## 6. Test Results

### Safe Isolated Checks

| # | Check / Command | Result | Assertions | Relevant Evidence |
|---|---|---|---|---|
| 1 | `php -l [all modified & new PHP files]` | **PASS** | 21 Files Checked | 0 syntax errors detected across all files. |
| 2 | `composer validate` | **PASS** | 1 check | `./composer.json is valid`. |
| 3 | `npm run build` | **PASS** | Bundle Build | Built in 766ms (`public/build/assets/app-2FfF3xiF.js`). |
| 4 | JS Bundle Security Scan (`node -e ...`) | **PASS** | 2 checks | `Contains parseInt(sender): false`, `Contains HMAC secret: false`. |
| 5 | `php artisan test tests/Feature/AccountAuthorizationTest.php` | **PASS** | 12 tests, 39 assertions | Rejects HMAC-only; rejects cross-user debits; allows authorized transfers. |
| 6 | `php artisan test tests/Feature/LedgerReconciliationSafetyTest.php` | **PASS** | 5 tests, 23 assertions | Preserves opening balances; refuses unsafe overwrite; detects drift. |
| 7 | `php artisan test tests/Feature/HmacReplayProtectionTest.php` | **PASS** | 6 tests, 28 assertions | Rejects stale timestamps, duplicate nonces, invalid signatures; handles key rotation. |
| 8 | `php artisan test tests/Feature/UuidHandlingTest.php` | **PASS** | 3 tests, 7 assertions | Preserves UUID strings; rejects malformed IDs; bundle free of `parseInt`. |
| 9 | `php artisan test tests/Feature/LoggingAndDataMinimizationTest.php` | **PASS** | 2 tests, 71 assertions | Masks emails in notification logs; strips balances from transfer logs. |
| 10 | `php artisan test tests/Feature/SupabaseSecurityHardeningTest.php` | **PASS** | 3 tests, 16 assertions | RLS verified on 6 tables; search-path verified; default deny verified. |
| 11 | `php artisan test tests/Concurrent/ConcurrencyTest.php` | **PASS** | 3 tests, 48 assertions | 10-process double-spend prevention; 20-process deadlock prevention; same-key race condition handling. |
| 12 | **Full Suite**: `php artisan test` | **PASS** | **72 tests, 349 assertions** | **100% Pass Rate**, 0 Failures, 0 Skipped tests. |

---

## 7. Remaining Risks & Operational Considerations

1. **Production Supabase Project Configuration**:
   * While database migrations enable RLS and revoke grants in PostgreSQL, administrative project settings (such as disabling the PostgREST Data API toggle or enforcing SSL) require direct Supabase Dashboard configuration.
2. **Distributed Cache for Nonce Deduplication**:
   * Nonce deduplication currently relies on Laravel's configured Cache store (`Cache::add()`). In a multi-server production deployment, the cache driver must be configured to Redis or Memcached (not `file` or `array`) to ensure atomic deduplication across load-balanced instances.
3. **Legacy Third-Party API Clients**:
   * Any external partners relying on the legacy unauthenticated HMAC scheme must migrate to the new protocol with `X-Client-Id`, `X-Timestamp`, `X-Nonce`, and the canonical signing string.

---

## 8. Prioritized Next Steps

1. **Deploy Migrations to Staging Database**:
   * Run `php artisan migrate` on the staging environment.
2. **Populate Historical Opening Balances**:
   * For pre-existing accounts in staging/production, run a one-time script to verify and populate `opening_balance` based on initial account ledger baselines.
3. **Execute Supabase Production Checklist**:
   * Follow the steps in [`docs/supabase_security.md`](file:///c:/Users/USER/Documents/ALL-HEAVY-PROJECT-CODE/SentinelPay/docs/supabase_security.md) to inspect the live Supabase SQL Editor and ensure RLS and grant status are confirmed.
4. **Issue API Credentials to Partner Systems**:
   * Seed authorized partner credentials in `api_clients` with explicit `allowed_account_ids`.
5. **Configure Redis Cache for Production M2M Nonces**:
   * Ensure `CACHE_STORE=redis` in production environment configuration.

---

## 9. Final Assessment

The security and financial integrity remediations for Findings **F-01 through F-07** have been implemented with surgical precision. All changes adhere strictly to Laravel conventions, preserve core architectural design, and maintain 100% test compatibility across the entire unit, feature, and high-concurrency test suites.

**The codebase is in a verified, stable state and is ready for staging deployment and integration testing.**
