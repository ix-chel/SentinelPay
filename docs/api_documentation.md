# SentinelPay API Documentation (v1)

This document provides the complete, authoritative specification for all REST API endpoints in SentinelPay.

## Base URL
All API requests must be prefixed with `/api/v1`.

## Local API Smoke Test (PowerShell 7)

Complete the [local quickstart](../README.md#local-quickstart) and keep `php artisan serve` running. Use the demo password printed by the seeder. This walkthrough transfers USD 10.00 between the seeded accounts each time it runs.

```powershell
$api = 'http://localhost:8000/api/v1'
$password = Read-Host 'Demo password from seeding' -MaskInput
$login = Invoke-RestMethod -Method Post -Uri "$api/auth/login" `
    -Headers @{ Accept = 'application/json' } -ContentType 'application/json' `
    -Body (@{ email = 'alice@sentinelpay.io'; password = $password } | ConvertTo-Json)
$headers = @{ Accept = 'application/json'; Authorization = "Bearer $($login.data.token)" }

$accounts = Invoke-RestMethod -Uri "$api/accounts" -Headers $headers
$sender = $accounts.data | Where-Object { $_.currency -eq 'USD' -and $_.is_active } | Select-Object -First 1
$recipient = $accounts.demo_recipient
if (!$sender -or !$recipient) { throw 'Seeded USD demo accounts were not found.' }

$balanceUrl = "$api/accounts/$($sender.id)/balance"
$before = (Invoke-RestMethod -Uri $balanceUrl -Headers $headers).data.balance
$transfer = @{
    sender_account_id = $sender.id
    receiver_account_id = $recipient.id
    currency = 'USD'
    amount = '10.00'
    idempotency_key = [guid]::NewGuid().ToString()
}
$request = @{ Method = 'Post'; Uri = "$api/transfers"; Headers = $headers; ContentType = 'application/json' }
$body = $transfer | ConvertTo-Json
$first = Invoke-RestMethod @request -Body $body -StatusCodeVariable firstStatus
$retry = Invoke-RestMethod @request -Body $body -StatusCodeVariable retryStatus
$transfer.amount = '1.00'
$conflict = Invoke-RestMethod @request -Body ($transfer | ConvertTo-Json) `
    -SkipHttpErrorCheck -StatusCodeVariable conflictStatus
$after = (Invoke-RestMethod -Uri $balanceUrl -Headers $headers).data.balance

Invoke-RestMethod -Method Post -Uri "$api/auth/logout" -Headers $headers | Out-Null
Invoke-RestMethod -Uri $balanceUrl -Headers $headers `
    -SkipHttpErrorCheck -StatusCodeVariable revokedStatus | Out-Null

if ($firstStatus -ne 201 -or $retryStatus -ne 201 -or !$first.data.transaction_id -or
    $retry.data.transaction_id -ne $first.data.transaction_id -or
    $conflictStatus -ne 409 -or $conflict.error -ne 'IDEMPOTENCY_CONFLICT' -or
    ([decimal]$before - [decimal]$after) -ne 10 -or $revokedStatus -ne 401) {
    throw 'Unexpected transfer, balance, or logout result.'
}
"Passed. Transfer $($first.data.transaction_id). Balance $before -> $after USD."
```

## Security & Authentication Architecture

- **Browser transfers** use a Sanctum bearer token. The authenticated user must own the sender account.
- **Machine-to-machine transfers** use an active API client, HMAC-SHA256 request signing, and authorization to debit the sender account.
- **Account reads and logout** require a Sanctum bearer token. Account balances and transaction history are available to the account owner.
- **Login and health** are public and rate limited.

---

## Rate Limiting Policy

| Endpoint | Method | Rate Limit | Protection Objective |
|---|---|---|---|
| `/auth/login` | `POST` | 5 req / min | Brute-force & credential stuffing prevention |
| `/auth/logout` | `POST` | 60 req / min | Session cleanup throttling |
| `/transfers` | `POST` | 30 req / min | Financial flooding & wallet draining defense |
| `/accounts` | `GET` | 60 req / min | Account enumeration throttling |
| `/accounts/{id}/balance` | `GET` | 60 req / min | Polling defense |
| `/accounts/{id}/transactions` | `GET` | 60 req / min | Query flood defense |
| `/health` | `GET` | 120 req / min | Uptime monitoring |

---

## API Endpoints

### 1. Health Probe
- **Endpoint**: `GET /api/v1/health`
- **Headers**: None
- **Response `200 OK`**:
```json
{
  "status": "ok",
  "service": "SentinelPay",
  "timestamp": "2026-09-22T17:31:35+00:00"
}
```

---

### 2. User Login
Authenticate and obtain a Sanctum Bearer token.
- **Endpoint**: `POST /api/v1/auth/login`
- **Headers**: `Content-Type: application/json`
- **Request Body**:
```json
{
  "email": "operator@sentinelpay.io",
  "password": "SecretPassword123"
}
```
- **Response `200 OK`**:
```json
{
  "status": "success",
  "message": "Authenticated successfully.",
  "data": {
    "token": "1|8f921...plainTextToken",
    "token_type": "Bearer",
    "user": {
      "id": "01a0c9f0-9252-71b9-a27c-d47a4eabbe34",
      "name": "Operator",
      "email": "operator@sentinelpay.io",
      "accounts": [
        {
          "id": "01a0c9f0-9252-71b9-a27c-d47a4eabbe34",
          "balance": "10000.00",
          "currency": "USD",
          "is_active": true
        }
      ]
    }
  }
}
```
- **Error Responses**:
  - `401 Unauthorized`: `"The provided credentials are incorrect."`
  - `422 Unprocessable Entity`: Validation failed on email or password.

---

### 3. User Logout
Revokes the current Sanctum token.
- **Endpoint**: `POST /api/v1/auth/logout`
- **Headers**: `Authorization: Bearer <sanctum_token>`
- **Response `200 OK`**:
```json
{
  "status": "success",
  "message": "Token revoked. You have been logged out."
}
```

---

### 4. List User Accounts
Returns all accounts owned by the authenticated user.

In local and testing environments, each seeded demo user can receive an optional top-level `demo_recipient` object with the other demo user's display `name` and active USD account `id` and `currency`.
- **Endpoint**: `GET /api/v1/accounts`
- **Headers**: `Authorization: Bearer <sanctum_token>`
- **Response `200 OK`**:
```json
{
  "status": "success",
  "data": [
    {
      "id": "01a0c9f0-9252-71b9-a27c-d47a4eabbe34",
      "balance": "10000.00",
      "currency": "USD",
      "is_active": true,
      "created_at": "2026-09-22T00:00:00.000000Z"
    }
  ]
}
```

---

### 5. Check Account Balance
Retrieve current available balance for an account. Requires ownership.
- **Endpoint**: `GET /api/v1/accounts/{account_id}/balance`
- **Headers**: `Authorization: Bearer <sanctum_token>`
- **Response `200 OK`**:
```json
{
  "status": "success",
  "data": {
    "account_id": "01a0c9f0-9252-71b9-a27c-d47a4eabbe34",
    "balance": "10000.00",
    "currency": "USD",
    "is_active": true
  }
}
```
- **Error Responses**:
  - `403 Forbidden`: Account does not belong to authenticated user (`"FORBIDDEN"`).
  - `404 Not Found`: Account does not exist.

---

### 6. Get Account Transactions
Retrieve paginated transaction history for an account. Requires ownership.
- **Endpoint**: `GET /api/v1/accounts/{account_id}/transactions?per_page=20`
- **Headers**: `Authorization: Bearer <sanctum_token>`
- **Response `200 OK`**:
```json
{
  "status": "success",
  "data": {
    "current_page": 1,
    "data": [
      {
        "id": "3a1e204c-...",
        "idempotency_key": "4f8a12e9-...",
        "sender_id": "01a0c9f0-...",
        "receiver_id": "02b1d8e1-...",
        "amount": "150.00",
        "currency": "USD",
        "status": "completed",
        "created_at": "2026-09-22T17:35:00.000000Z"
      }
    ],
    "per_page": 20,
    "total": 1
  }
}
```

---

### 7. Execute Fund Transfer
Send JSON to `POST /api/v1/transfers` with `Content-Type: application/json` and `Accept: application/json`. Choose one authentication channel.

- **Browser** sends `Authorization: Bearer <sanctum_token>`. The browser does not need a signing secret.
- **Machine-to-machine** sends `X-Client-Id`, `X-Timestamp` (Unix seconds within 300 seconds of server time), `X-Nonce` (a fresh value of at least 16 characters), and `X-Signature`. The signature is the hex HMAC-SHA256 of `clientId + "\n" + timestamp + "\n" + nonce + "\n" + rawJsonBody` using that API client's signing secret. Retries keep the transfer body and idempotency key and use a fresh nonce and signature.

The request body contains the account UUIDs, amount, currency, and idempotency key.

```json
{
  "sender_account_id": "01a0c9f0-9252-71b9-a27c-d47a4eabbe34",
  "receiver_account_id": "02b1d8e1-4567-89ab-cdef-0123456789ab",
  "amount": "150.00",
  "currency": "USD",
  "idempotency_key": "unique-request-uuid-here"
}
```
The initial successful request and an identical retry both return `201 Created` with the same transaction ID. A matching retry has one combined effect on the balances and ledger.

```json
{
  "status": "success",
  "message": "Transfer completed successfully.",
  "data": {
    "transaction_id": "5e1b2390-...",
    "idempotency_key": "unique-request-uuid-here",
    "sender_id": "01a0c9f0-9252-71b9-a27c-d47a4eabbe34",
    "receiver_id": "02b1d8e1-4567-89ab-cdef-0123456789ab",
    "amount": "150.00",
    "currency": "USD",
    "status": "completed",
    "created_at": "2026-09-22T17:35:00.000000Z"
  }
}
```
- **Error Responses**:
  - `401 Unauthorized`: Invalid or missing identity, missing M2M authentication headers, expired timestamp, or reused nonce.
  - `403 Forbidden`: Invalid signature, inactive account, or sender outside the caller's authorization.
  - `404 Not Found`: Account ID not found.
  - `409 Conflict`: Idempotency key reused with a different payload.
    ```json
    {
      "status": "error",
      "error": "IDEMPOTENCY_CONFLICT",
      "message": "The idempotency key is already associated with a different request."
    }
    ```
  - `422 Unprocessable Entity`: Insufficient funds, self-transfer, or invalid format.
