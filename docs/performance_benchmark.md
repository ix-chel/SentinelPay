# Transfer Service Benchmark

The benchmark measures the Laravel transfer service directly against a local PostgreSQL instance. It runs one PHP process with synthetic USD accounts and fixed USD 1.00 transfers. The command uses the in-process idempotency cache and disables application logs during measurement. HTTP routing, authentication, rate limiting, external Redis, and notification publishing are outside the measured interval.

## Reproduce

Complete the [local quickstart](../README.md#local-quickstart) and create the dedicated database once.

```sh
docker exec sentinelpay-local createdb -U sentinelpay sentinelpay_benchmark
```

Run the migrations and benchmark in a shell configured for the local quickstart database connection.

```sh
DB_DATABASE=sentinelpay_benchmark php artisan migrate
DB_DATABASE=sentinelpay_benchmark php artisan benchmark:transfers --requests=500 --warmup=25
```

In a dedicated PowerShell session, set the database for both commands.

```powershell
$env:DB_DATABASE = 'sentinelpay_benchmark'
php artisan migrate
php artisan benchmark:transfers --requests=500 --warmup=25
```

Each run creates a fresh pair of test accounts and retains its fixtures in the benchmark database. Keep the notification scheduler pointed at the application database.

## Reference Runs

December 15, 2026. Windows, PHP 8.5.10, PostgreSQL 18 over loopback, 25 unmeasured warm-up transfers, and 500 measured calls per workload.

| Run | Workload | Successful calls per second | p95 call latency | Errors |
| --- | --- | ---: | ---: | ---: |
| 1 | New transfer | 287.58 | 4.174 ms | 0 / 500 (0.00%) |
| 1 | Same-key retry | 2,833.02 | 0.519 ms | 0 / 500 (0.00%) |
| 2 | New transfer | 233.90 | 5.451 ms | 0 / 500 (0.00%) |
| 2 | Same-key retry | 2,279.32 | 0.651 ms | 0 / 500 (0.00%) |

Throughput divides successful calls by elapsed time. The p95 uses the nearest-ranked latency across all attempts. The second run reused the database and created a new pair of fixture accounts.

The benchmark verifies the final balances and the row counts. Each run produced 526 transactions, 1,052 ledger entries, and 526 outbox events, including the warm-up transfers and one transfer used to seed the retry key. The measured retries returned that original transaction ID.
