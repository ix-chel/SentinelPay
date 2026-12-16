# SentinelPay 2.0

SentinelPay is a payment transfer API and operations dashboard built with Laravel 12, PostgreSQL, Blade, Vite, and Tailwind CSS. A transfer updates both balances and records a debit and credit in one database transaction. A retry with the same idempotency key and payload returns the original transaction.

[Try the 90-second demo](#90-second-idempotency-demo) · [API reference](docs/api_documentation.md) · [CI runs](https://github.com/ix-chel/SentinelPay/actions/workflows/ci.yml)

## 90-Second Idempotency Demo

After the [quickstart](#local-quickstart), open the [local dashboard](http://localhost:8000) (`GET /`) and select **Sign in**. Use `alice@sentinelpay.io` and the demo password printed by `php artisan migrate --seed`. For this local demo, you can set `SENTINELPAY_DEMO_PASSWORD` in `.env` before seeding.

1. Open **Transfers**, choose **Send to Bob Demo**, and enter USD 10.00 if the amount is blank or already set to a different value. Select **Review Transfer**, then **Confirm & Submit**. Expect HTTP 201, a transaction ID, and Alice's balance reduced by USD 10.00.
2. Choose **Retry Same Request**. Expect HTTP 201 with the original transaction ID and the same post-transfer balance.
3. Choose **Try Changed Amount**. The dashboard submits a different amount using the original idempotency key. Expect HTTP 409 and the same post-transfer balance.

The receipt shows the HTTP responses and before-and-after readings from the sender's balance endpoint. The demo uses seeded accounts and writes to your local ledger.

[Browser walkthrough, screenshots, and PostgreSQL verification](docs/browser-transfer-demo.md)

The sign-in dialog sends `POST /api/v1/auth/login`. A successful login returns a Sanctum bearer token, which the dashboard uses to fetch accounts, read balances, and submit transfers. **Sign out** calls `POST /api/v1/auth/logout` to revoke the current token. The [PowerShell API walkthrough](docs/api_documentation.md#local-api-smoke-test-powershell-7) exercises the same flow directly.

![Transfer receipt showing HTTP 201 for the original request and retry, HTTP 409 for the changed amount, and a single balance change](docs/images/idempotency-demo.png)

## Design Decisions

- **One database transaction** keeps both account updates and their ledger entries together. PostgreSQL row locks serialize competing transfers that share an account.
- **A unique key and payload fingerprint** let PostgreSQL resolve retries even when the cache is empty. The fingerprint detects when the same key is used for different transfer data.
- **Page-scoped dashboard metrics** use the selected account's loaded transaction page and currency. Simulated infrastructure charts are labeled **DEMO**.

```mermaid
sequenceDiagram
    participant Browser
    participant Laravel
    participant PostgreSQL
    Browser->>Laravel: Submit transfer with bearer token and idempotency key
    Laravel->>PostgreSQL: Lock accounts by UUID and commit debit, credit, and ledger
    Laravel-->>Browser: 201 with transaction ID
    Browser->>Laravel: Retry the same payload with the same key
    Laravel-->>Browser: 201 with the original transaction ID
    Browser->>Laravel: Submit a changed amount with the same key
    Laravel-->>Browser: 409 idempotency conflict
```

## Local Quickstart

Use PHP 8.4, Composer 2, Node.js 24 with npm, and Docker for PostgreSQL 16. Enable `bcmath`, `fileinfo`, `mbstring`, `openssl`, `pdo_pgsql`, `sockets`, `dom`, and `xmlwriter` in PHP. The locked test dependencies require PHP 8.3+, and Vite requires Node.js ^20.19.0 or >=22.12.0.

1. From the cloned repository, install the locked dependencies and copy the environment template.

   ```sh
   composer install
   npm ci
   cp .env.example .env
   ```

   In PowerShell, use `Copy-Item .env.example .env` for the copy.

2. Start a PostgreSQL container bound to localhost.

   ```sh
   docker run --detach --name sentinelpay-local --publish 127.0.0.1:5432:5432 --env POSTGRES_DB=sentinelpay --env POSTGRES_USER=sentinelpay --env POSTGRES_PASSWORD=sentinelpay_local postgres:16
   docker exec sentinelpay-local pg_isready -h 127.0.0.1 -U sentinelpay -d sentinelpay
   ```

   Repeat the readiness command until it reports `accepting connections`. On subsequent runs, use `docker start sentinelpay-local`.

3. Point `.env` at the local database before running migrations or seeding. Set `APP_ENV=local` and clear `DB_URL` if it points to another database.

   ```ini
   DB_CONNECTION=pgsql
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_DATABASE=sentinelpay
   DB_USERNAME=sentinelpay
   DB_PASSWORD=sentinelpay_local
   DB_SSLMODE=prefer
   ```

4. Generate the application key, populate the demo database, and start the app.

   ```sh
   php artisan key:generate
   php artisan migrate --seed
   npm run build
   php artisan serve
   ```

   Open [the dashboard](http://localhost:8000) and follow the [idempotency demo](#90-second-idempotency-demo). The [health endpoint](http://localhost:8000/api/v1/health) reports whether the API responds. For live frontend changes during development, run `npm run dev` in a separate terminal.

## Testing

The database tests run migrations and reset the schema, so create a dedicated test database once in the local container.

```sh
docker exec sentinelpay-local createdb -U sentinelpay sentinelpay_test
```

With the frontend built and `proc_open` enabled, run the unit, feature, and concurrent suites.

```sh
php artisan config:clear
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=sentinelpay_test DB_USERNAME=sentinelpay DB_PASSWORD=sentinelpay_local php artisan test --fail-on-skipped
```

In a dedicated PowerShell session, run the following commands.

```powershell
php artisan config:clear
$env:DB_CONNECTION = 'pgsql'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '5432'
$env:DB_DATABASE = 'sentinelpay_test'
$env:DB_USERNAME = 'sentinelpay'
$env:DB_PASSWORD = 'sentinelpay_local'
php artisan test --fail-on-skipped
```

To rerun the lock-order scenario, append `--testsuite=Concurrent --filter="prevents deadlock"` to the test command. The test starts independent PHP processes that transfer in opposite directions, then verifies the result against PostgreSQL.

To run only the tests for login and logout, demo account discovery, and transfer behavior, use `php artisan test --filter='AuthTest|PortfolioDemoTest|TransferTest'` with the same dedicated test database settings.

[GitHub Actions](.github/workflows/ci.yml) builds the frontend and runs all three suites on pushes and pull requests against a fresh PostgreSQL service.

The browser demo produced one transaction and two ledger entries across all three requests. The [concurrency suite](tests/Concurrent/ConcurrencyTest.php) covers competing debits, transfers in opposite directions, and concurrent requests sharing one key. The [recovery suite](tests/Feature/TransferDependencyRecoveryTest.php) covers idempotency cache failure, outbox rollback, and queue recovery.

## Benchmark

Two single-process runs on local PostgreSQL 18 each completed 500 new transfers and 500 same-key retries with zero errors. New transfers reached **234–288/s** at **4.17–5.45 ms p95**. Same-key retries reached **2,279–2,833/s** at **0.52–0.65 ms p95**. [Benchmark setup and results](docs/performance_benchmark.md)

## Transfer Design

- The dashboard calls the Laravel API at `/api/v1/*`. It uses Sanctum bearer tokens. Machine-to-machine requests use an authorized HMAC client with a timestamp and nonce.
- The transfer query uses `ORDER BY id FOR UPDATE` to acquire both account locks in the same UUID order for either transfer direction. The locks are held until the transaction commits or rolls back.
- PostgreSQL enforces a unique idempotency key, with the application cache accelerating lookups. Reusing the key with a different payload returns HTTP 409.
- Notification events are committed with the transfer. A scheduled publisher retries queue failures separately. Use `php artisan notifications:publish` to run the publisher with the local sync driver. [Outbox operations](docs/deployment_guide.md#notification-outbox)

| Table | Data and constraints |
| --- | --- |
| `accounts` | Account UUID, owner, currency, and nonnegative balance |
| `transactions` | Transaction UUID, sender, receiver, positive amount, status, and unique idempotency key |
| `ledgers` | Account, transaction, debit or credit, amount, and resulting balance. PostgreSQL triggers reject updates and deletes. |

See the [architecture notes](docs/architecture_docs.md), [authentication contract](docs/api_documentation.md#security--authentication-architecture), and [deployment guide](docs/deployment_guide.md).

## License

MIT © SentinelPay
