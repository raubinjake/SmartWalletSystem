# Smart Wallet System

A backend for a simple digital wallet service (Laravel 12, token auth). The goal is a **money system
that is correct and reliable**: balances never go negative, money is never lost or duplicated, and the
system behaves correctly under concurrent requests.

**Repository:** https://github.com/raubinjake/SmartWalletSystem

> Built against the brief "Laravel and Angular/React Practical". **Scope note:** requirement #4
> (append-only ledger / full traceability) was explicitly removed from scope, so `wallets.balance_minor`
> is the system of record. A `transactions` table still records every money event (powering history,
> idempotency, audit, and auto-retry) — there is no double-entry ledger. See `PLAN.md` for the full
> design rationale.

## Why it is correct (the important part)

| Concern | Mechanism |
|---|---|
| **Money representation** | Signed `BIGINT` **minor units** (paise/cents) end-to-end. Never floats. |
| **No negative balance** | App-level funds check inside a lock **plus** a DB `CHECK (balance_minor >= 0)` backstop. |
| **No double-spend under concurrency** | Every movement runs in a `DB::transaction` that locks the affected wallets with `SELECT ... FOR UPDATE`, in **ascending wallet-id order** (no deadlock cycles), checking funds **after** acquiring the lock. |
| **At-most-once money** | Balance mutation **and** `status='completed'` commit in the *same* locked transaction, guarded by a status re-check. Re-running a finished payment is a no-op — this is also the auto-retry crash-safety guarantee. |
| **Idempotent requests** | Two layers: (1) source-level — `UNIQUE(initiator_user_id, idempotency_key)` on `transactions` means one logical request can only ever create one money-moving transaction (so a stale-lock reclaim or a crash between the money commit and the response cache cannot double-spend); (2) the `idempotency_keys` table caches the response for fast replay, returns `409` for in-flight duplicates and `422` for payload mismatches. The key is released if the operation throws, so legitimate retries aren't blocked. |
| **Auto-retry without double-charge** | The scheduler row is **atomically claimed** (`retry_scheduled → processing`, incrementing `attempts` in one conditional UPDATE) before any gateway/money work, so overlapping ticks can't double-authorize or over-count attempts. Retries re-run the **same** transaction row through the locked core (never the HTTP replay path); the status guard guarantees money moves once. |
| **Off-request work** | Audit + notification run in queued jobs dispatched with `DB::afterCommit()`, idempotent via `UNIQUE(transaction_id, action)`. |

## Requirements coverage

| # | Requirement | Where |
|---|---|---|
| 1 | Registration/login, token auth | Sanctum, `AuthController`, `routes/api.php` |
| 2 | A wallet per user | `wallets` table; user+wallet created atomically at registration |
| 3 | Deposit / withdraw / transfer | `WalletService`, `WalletController`, `TransferController` |
| ~~4~~ | ~~Full ledger traceability~~ | **Out of scope** (basic history retained via `transactions`) |
| 5 | Safe concurrency, no double-spend | `WalletService::applyMovement` (FOR UPDATE + ordered locks) |
| 6 | Idempotency | `EnsureIdempotency` middleware + `IdempotencyService` |
| 7 | Own-wallet authorization | `WalletPolicy`, wallet derived from `auth()->user()` |
| 8 | Rate limiting | `throttle:money` (20/min/user), `throttle:auth` (5/min/IP+email) |
| 9 | Clean service layer, validation, clear errors | `app/Services`, FormRequests, central JSON error envelope |
| 10 | Audit + notification via background job | `RecordAuditLogJob`, `SendTransferNotificationJob` (afterCommit) |
| 11 | Optional auto-retry (max 3, temporary only, notify) | `PaymentRetryService`, `RetryPaymentJob`, `payments:process-retries` |

Every requirement has a test (38 tests / 160 assertions). See `tests/`.

## Requirements

- PHP 8.2+
- Composer
- **MySQL 8+ / InnoDB** (required — `SELECT ... FOR UPDATE` is a no-op on SQLite, which would make
  the concurrency guarantees silently untested)

## Setup

```bash
git clone git@github.com:raubinjake/SmartWalletSystem.git
cd SmartWalletSystem

composer install
cp .env.example .env          # if you don't already have a .env
php artisan key:generate

# Create databases (app + test)
mysql -uroot -e "CREATE DATABASE IF NOT EXISTS smart_wallet CHARACTER SET utf8mb4;
                 CREATE DATABASE IF NOT EXISTS smart_wallet_test CHARACTER SET utf8mb4;"
```

Set the database block in `.env` (and confirm the queue/cache use the database driver — no Redis needed):

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=smart_wallet
DB_USERNAME=root
DB_PASSWORD=

QUEUE_CONNECTION=database
CACHE_STORE=database
MAIL_MAILER=log
```

```bash
php artisan migrate
```

## Running it

The API server **and** two background processes are required for the full feature set:

```bash
php artisan serve            # HTTP API on http://127.0.0.1:8000
php artisan queue:work       # REQUIRED: runs audit + notification jobs (and retry jobs)
php artisan schedule:work    # REQUIRED: drives auto-retry (runs payments:process-retries every minute)
```

> In production, replace `schedule:work` with a single cron entry: `* * * * * php artisan schedule:run`.
> Without `queue:work`, audit logs and notifications are never written; without the scheduler,
> auto-retry never fires.

## API

All money endpoints require `Authorization: Bearer <token>` and an `Idempotency-Key` header.
Errors use one envelope: `{"error": {"code": "...", "message": "..."}}`. Money is always integer minor units.

> **Interactive docs (Swagger UI):** once the server is running, open
> **<http://127.0.0.1:8000/>** or **<http://127.0.0.1:8000/docs/>** (the root URL `/` automatically redirects to `/docs/`). The page is fully static (no DB needed) and is driven by the
> OpenAPI 3.0 spec at [`public/docs/openapi.yaml`](public/docs/openapi.yaml), also reachable at
> `/docs/openapi.yaml`. Use the **Authorize** button to paste a bearer token, then "Try it out" any
> endpoint.

| Method | Path | Notes |
|---|---|---|
| POST | `/api/register` | `{name,email,password}` → `{user, token}` |
| POST | `/api/login` | `{email,password}` → `{token}` |
| POST | `/api/logout` | revokes current token |
| GET | `/api/wallet` | caller's balance |
| GET | `/api/wallet/transactions` | paginated history |
| POST | `/api/wallet/deposit` | `{amount_minor}` |
| POST | `/api/wallet/withdraw` | `{amount_minor}` |
| POST | `/api/transfers` | `{to_user_id, amount_minor, auto_retry?}` → `201` (done) or `202` (retry scheduled) |
| GET | `/api/transfers/{uuid}` | poll a transfer's status |

### Quick walkthrough

```bash
B=http://127.0.0.1:8000/api
TOKEN=$(curl -s -X POST $B/register -H 'Accept: application/json' \
  -d 'name=Alice&email=alice@example.com&password=password123' | php -r 'echo json_decode(file_get_contents("php://stdin"))->token;')

# Deposit 100.00 (10000 minor). Re-sending with the same Idempotency-Key never double-credits.
curl -s -X POST $B/wallet/deposit -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Idempotency-Key: dep-1' -d 'amount_minor=10000'

# Transfer 30.00 to user 2, with auto-retry enabled
curl -s -X POST $B/transfers -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' \
  -H 'Idempotency-Key: tr-1' -d 'to_user_id=2&amount_minor=3000&auto_retry=1'
```

## Tests

**44 tests / 183 assertions**, run against the `smart_wallet_test` MySQL database (configured in
`phpunit.xml`). MySQL is mandatory: `SELECT ... FOR UPDATE` is a no-op on SQLite, so the concurrency
tests would silently pass there.

```bash
DB_DATABASE=smart_wallet_test php artisan migrate    # ensure the test schema exists
php artisan test                                     # run everything
php artisan test --filter=ConcurrencyTest            # run one group
```

Every numbered requirement is backed by at least one test. The suite uses `DatabaseTruncation` (not a
wrapping transaction) so real `COMMIT`s happen — required for `FOR UPDATE` locking and for
`DB::afterCommit()` queued jobs to fire.

### Test catalogue

#### `tests/Unit/FailureClassifierTest.php` — temporary vs permanent failures (req 11)
| Test | Asserts |
|---|---|
| temporary payment exception is temporary | a `TemporaryPaymentException` is retryable |
| insufficient funds is permanent | a domain rejection is never retried |
| generic exception is permanent | unknown errors default to permanent |
| database deadlock is temporary | MySQL deadlock / lock-wait (1213/1205, SQLSTATE 40001) is retryable |

#### `tests/Feature/AuthTest.php` — auth & wallet provisioning (req 1, 2)
| Test | Asserts |
|---|---|
| registration creates user wallet and token | user + wallet created atomically; bearer token issued |
| registration rejects duplicate email | `422 VALIDATION_ERROR` |
| login returns token with correct password | `200` + token |
| login rejects wrong password | `401 INVALID_CREDENTIALS` |
| protected route requires token | `401 UNAUTHENTICATED` without a token |

#### `tests/Feature/WalletOperationsTest.php` — money movement & validation (req 3, 9)
| Test | Asserts |
|---|---|
| deposit increases balance and records a transaction | balance credited; `transactions` row written |
| withdraw decreases balance | balance debited correctly |
| withdraw beyond balance is rejected and leaves balance untouched | `422 INSUFFICIENT_FUNDS`; no mutation |
| transfer moves money and conserves total | sender − X, recipient + X, **total conserved** |
| transfer beyond balance moves no money | `422`; both balances unchanged |
| self transfer is rejected | `422 INVALID_RECIPIENT` |
| non positive amounts are rejected | `0` / negative → `422 VALIDATION_ERROR`; no transaction created |

#### `tests/Feature/IdempotencyTest.php` — idempotency contract (req 6)
| Test | Asserts |
|---|---|
| replaying the same key moves money only once | one transaction; cached body; `Idempotent-Replayed` header |
| reusing a key with a different payload is rejected | `422 IDEMPOTENCY_KEY_REUSE` |
| missing key is rejected | `422 IDEMPOTENCY_KEY_REQUIRED` |
| in flight duplicate is conflicted then replays once completed | in-progress duplicate → `409 REQUEST_IN_PROGRESS` |
| completed key replays and mismatch is reuse | completed key replays; different hash → reuse error |
| unique constraint enforces one row per user and key | `UNIQUE(user_id, key)` rejects a second row |

#### `tests/Feature/IdempotencyHardeningTest.php` — audit regressions: at-most-once money
| Test | Asserts |
|---|---|
| rerunning a transfer with the same key never double spends | a re-run (stale-reclaim / crash window) resolves to the same transaction; money moves once |
| replaying a failed operation resurfaces the same error without side effects | a failed op replays the same error; no new transaction |
| a thrown operation releases the idempotency key so retries are not blocked | a 4xx releases the key; not left dangling `in_progress` |

#### `tests/Feature/AuthorizationTest.php` — ownership & isolation (req 7)
| Test | Asserts |
|---|---|
| a third party cannot read someone elses transaction | outsider → `403`; participant/initiator → `200` |
| wallet endpoint only returns callers own wallet | `GET /wallet` is always the caller's |
| transaction history only shows own transactions | history is scoped to the caller's wallet |

#### `tests/Feature/RateLimitTest.php` — throttling (req 8)
| Test | Asserts |
|---|---|
| money endpoints are rate limited per user | 21st request/min → `429 RATE_LIMITED` + `Retry-After` |
| login is rate limited per ip and email | 6th login/min → `429` |

#### `tests/Feature/BackgroundJobsTest.php` — off-request work (req 10)
| Test | Asserts |
|---|---|
| transfer dispatches audit and notification jobs after commit | both jobs pushed via `afterCommit` |
| transfer records audit and notifies both participants | `audit_logs` row + 2 notifications written |
| audit entry is not duplicated when the job reruns | `UNIQUE(transaction_id, action)` → no duplicate on re-run |
| no success audit or notification when the transfer fails | a failed transfer produces no success audit/notification |

#### `tests/Feature/AutoRetryTest.php` — auto-retry state machine (req 11)
| Test | Asserts |
|---|---|
| a temporary failure schedules a retry without moving money | status `retry_scheduled`; balances untouched |
| retry succeeds and moves money exactly once | scheduler runs it → `completed`; money moved once |
| payment fails after three exhausted retries | 3 attempts → `failed`; no money moved; failure notified |
| a permanent failure is never retried | permanent error → `failed` immediately; zero retries scheduled |
| a double dispatched retry is claimed once | overlapping dispatch → attempts incremented once; money once |
| failure handlers cannot clobber a completed transaction | guarded transitions never move a `completed` row back (no double-spend) |
| scheduler reaps a stuck processing payment | a crashed-mid-retry `processing` row is recovered |
| reapplying a completed payment is a no op | re-running `applyMovement` on a completed tx moves no money (crash-safety) |

#### `tests/Feature/ConcurrencyTest.php` — the headline (req 5), real OS processes on MySQL
| Test | Asserts |
|---|---|
| two parallel transfers cannot double spend | two simultaneous full-balance transfers → exactly one succeeds; balance ends at `0`, never negative |
| opposing transfers do not deadlock | A→B and B→A racing both complete (ascending-id lock order); net zero |

## Design notes & assumptions

- **No system/house wallet.** With the ledger out of scope, deposits credit and withdrawals debit the
  user's wallet directly. The external funding source/sink of a deposit/withdrawal is assumed, not modelled.
- **Balance is the system of record.** Because there is no reconciling ledger, **all** balance mutation must
  flow through `WalletService::applyMovement` — no controller or job writes `balance_minor` directly.
- **READ COMMITTED** isolation is set on the MySQL connection (`config/database.php`) to avoid REPEATABLE
  READ gap-lock surprises while `FOR UPDATE` still provides row-level mutual exclusion.
- **PaymentGateway** is an injectable seam (`ApprovingPaymentGateway` by default) representing an external
  processor; it is where auto-retry's "temporary failure" originates and where tests inject flakiness.
