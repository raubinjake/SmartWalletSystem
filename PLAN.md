# Digital Wallet Backend — Authoritative Execution Plan (Laravel 11, 4-Hour Take-Home)

> **Scope change:** Requirement **#4 (append-only ledger / full money-movement traceability) is removed.**
> `wallets.balance_minor` is now the **system of record** for balances. A `transactions` table still records
> every money event (so idempotency, audit, auto-retry, and a basic history endpoint keep working), but there
> is **no double-entry ledger, no system/house wallet, and no reconciliation invariant**. Money-correctness now
> rests entirely on the locked DB transaction (§4) and the atomic balance+status commit (§10).
>
> Requirement numbers below match the source document; **#4 is intentionally absent.**
>
> **As-built note:** the system was implemented, then hardened across two adversarial money-correctness
> audits. The idempotency design here was strengthened with a **source-level** guarantee —
> `UNIQUE(initiator_user_id, idempotency_key)` on `transactions`, so a duplicate request can never create
> a second money-moving row — plus status-guarded retry transitions and a stuck-`processing` reaper. The
> shipped behaviour is documented in `README.md`; this file is the original design rationale.

## 1. Summary & Key Design Decisions

The point of this build is a **provably correct money system**: no negative balances, no lost or duplicated money, correct under concurrency. Every decision below serves that goal.

- **Money representation:** Signed `BIGINT` **minor units** (paise/cents). Never float, never PHP decimal math. Currency stored as `CHAR(3)` default `INR`. The wire contract is **integer minor units** end-to-end (`amount_minor`), eliminating an entire off-by-100 bug class.
- **Balance = system of record:** `wallets.balance_minor` is authoritative, guarded by `CHECK (balance_minor >= 0)`. It is mutated **only** inside a locked DB transaction (§4). There is no ledger to reconcile against — correctness is enforced at write time, not reconstructed after the fact.
- **`transactions` = event record:** every deposit/withdraw/transfer is one row recording type, from/to wallet, amount, and status. This powers the history endpoint, idempotency linkage, audit, and the auto-retry state machine. (It is **not** a double-entry ledger; it does not separately reconcile to the balance.)
- **Concurrency:** **Pessimistic `SELECT … FOR UPDATE`** inside `DB::transaction`, locking the affected wallet rows in **ascending wallet-id order** over a **de-duplicated** id set. Funds check runs **after** acquiring locks. `DB::transaction(attempts: 3)` absorbs transient deadlocks.
- **Idempotency:** The **`UNIQUE(user_id, key)` DB constraint is the gate**, not an application read. Sequence: commit `in_progress` key → run money txn → update key to `completed` with cached response. Per-user, never global.
- **Auto-retry (no-double-charge guarantee):** Retries re-run the **same transaction row** through the locked money core **directly** (not the HTTP idempotency replay path). The money mutation and the `status='completed'` update **commit in the same locked transaction**, and the core re-checks `status` under the row lock before touching balances. A crash either commits both or neither; a re-run of an already-`completed` payment is a guarded no-op. The transaction `status` *is* the at-most-once guard.
- **Background work & failure classification:** Audit + notification jobs dispatched via `DB::afterCommit` on the `database` queue, idempotent by `(transaction_id, action)`. Permanent failures (`INSUFFICIENT_FUNDS`, validation, auth, self-transfer) are **never retried**; only deadlock / lock-timeout / transient gateway/DB errors are.

---

## 2. Tech Stack & Packages

| Concern | Choice | Rationale |
|---|---|---|
| Framework | Laravel 11 (PHP 8.2.30) | Required |
| Auth | **Laravel Sanctum** (token) | Simplest bearer-token auth, no OAuth overhead |
| DB | **MySQL 8 / InnoDB** | Row locks + `SELECT … FOR UPDATE` are mandatory for the concurrency strategy |
| Isolation | **`READ COMMITTED`** on the connection | Avoids MySQL gap-lock surprises while `FOR UPDATE` still gives row-level mutual exclusion; funds check never relies on snapshot reads |
| Queue | **`database`** (`jobs`, `failed_jobs`, `job_batches`) | No Redis in env; survives restart; inspectable |
| Cache / rate-limit store | **`database`** (`cache`, `cache_locks`) | No Redis; limiter and `Cache::lock` need a real store or they silently no-op |
| Scheduler | `schedule:run` via `* * * * *` cron (prod) / `schedule:work` (dev) | Drives auto-retry |
| Tests | PHPUnit/Pest against a **real MySQL test DB** | `lockForUpdate` is a no-op on SQLite — concurrency tests would falsely pass |

**`.env` essentials:** `DB_CONNECTION=mysql`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `MAIL_MAILER=log`.

---

## 3. Data Model (migration-ready)

All money columns are `BIGINT` minor units. Wallets carry an unconditional `CHECK (balance_minor >= 0)`.

### `users`
| col | type | constraints |
|---|---|---|
| id | BIGINT UNSIGNED | PK |
| name | VARCHAR(255) | |
| email | VARCHAR(255) | UNIQUE |
| password | VARCHAR(255) | bcrypt |
| timestamps | | |

### `wallets` (exactly one per user)
| col | type | constraints |
|---|---|---|
| id | BIGINT UNSIGNED | PK |
| user_id | BIGINT UNSIGNED | FK→users, **UNIQUE** (NOT NULL) |
| currency | CHAR(3) | DEFAULT 'INR' |
| balance_minor | BIGINT (signed) | NOT NULL DEFAULT 0; **`CHECK (balance_minor >= 0)`** |
| version | BIGINT UNSIGNED | DEFAULT 0 (optimistic defense-in-depth, bumped each write) |
| timestamps | | |

Indexes: `UNIQUE(user_id)`.

### `transactions` (one row per money event + payment state machine)
| col | type | constraints |
|---|---|---|
| id | BIGINT UNSIGNED | PK |
| uuid | CHAR(36) | UNIQUE, public id |
| type | ENUM('deposit','withdraw','transfer') | |
| status | ENUM('pending','processing','completed','retry_scheduled','failed') | |
| initiator_user_id | BIGINT UNSIGNED | FK→users |
| from_wallet_id | BIGINT UNSIGNED NULL | FK→wallets (NULL for deposit) |
| to_wallet_id | BIGINT UNSIGNED NULL | FK→wallets (NULL for withdraw) |
| amount_minor | BIGINT | positive magnitude |
| currency | CHAR(3) | |
| from_balance_after_minor | BIGINT NULL | optional snapshot for the history endpoint |
| to_balance_after_minor | BIGINT NULL | optional snapshot for the history endpoint |
| auto_retry | BOOLEAN | DEFAULT false |
| attempts | TINYINT UNSIGNED | DEFAULT 0 |
| max_attempts | TINYINT UNSIGNED | DEFAULT 3 |
| next_retry_at | TIMESTAMP NULL | |
| last_error_code | VARCHAR(64) NULL | |
| failure_reason | VARCHAR(255) NULL | |
| completed_at / failed_at | TIMESTAMP NULL | |
| timestamps | | |

Indexes: `UNIQUE(uuid)`, `INDEX(status, next_retry_at)` (scheduler scan), `INDEX(from_wallet_id, id)`, `INDEX(to_wallet_id, id)` (history queries).

### `idempotency_keys`
| col | type | constraints |
|---|---|---|
| id | BIGINT UNSIGNED | PK |
| user_id | BIGINT UNSIGNED | FK→users |
| key | VARCHAR(80) | client-supplied |
| request_hash | CHAR(64) | sha256(method+path+canonical body) |
| transaction_id | BIGINT UNSIGNED NULL | filled on success |
| response_code | SMALLINT NULL | cached |
| response_body | JSON NULL | cached |
| status | ENUM('in_progress','completed') | |
| locked_at | TIMESTAMP NULL | stale-lock recovery |
| expires_at | TIMESTAMP | TTL 24h |
| timestamps | | |

Constraint: **`UNIQUE(user_id, key)`** ← the idempotency gate (never global `UNIQUE(key)`).

### `audit_logs`
| col | type | constraints |
|---|---|---|
| id | BIGINT UNSIGNED | PK |
| actor_user_id | BIGINT UNSIGNED NULL | |
| transaction_id | BIGINT UNSIGNED NULL | |
| action | VARCHAR(64) | e.g. `transfer.completed` |
| metadata | JSON | amounts, wallet ids, ip, attempt no. |
| created_at | TIMESTAMP | |

Constraint: **`UNIQUE(transaction_id, action)`** ← de-dupes audit on queue retry.

**Framework tables:** `personal_access_tokens`, `jobs`, `failed_jobs`, `job_batches`, `cache`, `cache_locks`, `notifications`.

> **Removed vs. the original plan:** the `ledger_entries` table, its `UNIQUE(transaction_id, wallet_id, direction)` backstop, the `wallets.is_system` flag, and the system/house wallet seeder are all gone. Deposits/withdrawals now adjust the user's wallet directly (no counter-leg).

---

## 4. Concurrency & Atomicity Strategy

**Mechanism:** pessimistic row locks via `SELECT … FOR UPDATE` inside a single `DB::transaction`, with deterministic ascending-id lock ordering over a de-duplicated id set. The balance mutation **and** the transaction status update commit together.

```php
// Reused by the initial attempt AND the scheduler retry. Idempotent on the tx row's status.
DB::transaction(function () use ($txId) {
    $tx = Transaction::lockForUpdate()->findOrFail($txId);   // lock the payment row first

    // Status guard = the at-most-once money guarantee. A re-run of a finished payment no-ops.
    if (in_array($tx->status, ['completed', 'failed'], true)) {
        return; // already applied (or terminally failed) — do nothing
    }

    // De-dupe + deterministic order avoids A<->B deadlock cycles. NULLs (deposit/withdraw) filtered out.
    $ids = collect([$tx->from_wallet_id, $tx->to_wallet_id])->filter()->unique()->sort()->values();

    $wallets = Wallet::whereIn('id', $ids)
        ->orderBy('id')          // ascending lock order
        ->lockForUpdate()        // SELECT ... FOR UPDATE
        ->get()->keyBy('id');

    // Debit side (withdraw/transfer): funds check AFTER acquiring the lock, against the fresh row.
    if ($tx->from_wallet_id) {
        $from = $wallets[$tx->from_wallet_id];
        if ($from->balance_minor < $tx->amount_minor) {
            throw new InsufficientFundsException();          // permanent — never retried
        }
        $from->balance_minor -= $tx->amount_minor; $from->version++; $from->save();
        $tx->from_balance_after_minor = $from->balance_minor;
    }

    // Credit side (deposit/transfer).
    if ($tx->to_wallet_id) {
        $to = $wallets[$tx->to_wallet_id];
        $to->balance_minor += $tx->amount_minor; $to->version++; $to->save();
        $tx->to_balance_after_minor = $to->balance_minor;
    }

    $tx->status = 'completed'; $tx->completed_at = now(); $tx->save();
}, attempts: 3); // retry transient deadlock/lock-timeout; classified transient, not user-facing
```

**Why double-spend / negative balance is impossible:**
1. `FOR UPDATE` blocks any concurrent transaction from locking the same wallet row until commit. The funds check and the decrement are therefore **serialized** — the second transfer waits, then re-reads the *already-decremented* balance and fails the check. Two transfers cannot both pass on the same money.
2. **Ascending-id lock ordering** means A→B and B→A acquire locks in the same global order — no circular wait, no deadlock.
3. The balance mutation **and** `status='completed'` commit in **one ACID transaction**; a crash rolls back both — money is never moved without the status reflecting it, and an already-`completed` payment is a guarded no-op (this replaces the removed ledger backstop).
4. `CHECK (balance_minor >= 0)` is the DB backstop; the app-level check throws the clean `INSUFFICIENT_FUNDS` first, so a raw SQL error never surfaces. If it ever did, it is mapped to a **permanent** failure (never retried).

---

## 5. Idempotency Strategy

- **Key location:** required `Idempotency-Key: <uuid>` header on every mutating money endpoint (deposit/withdraw/transfer). Missing → `422 IDEMPOTENCY_KEY_REQUIRED`.
- **Uniqueness:** `idempotency_keys.UNIQUE(user_id, key)` — **per user**, never global. The DB constraint, not an app read, is the race gate.
- **Replay sequence:**
  1. **Commit** an `in_progress` row (`status`, `request_hash`, `locked_at`) in its **own** statement. If the unique constraint rejects it, the request is a duplicate → branch to step 4/5.
  2. Run the money transaction (§4), which creates the `transactions` row and links its id back to the key.
  3. **Update** the key row to `completed` with `response_code`/`response_body`/`transaction_id`.
  4. **Replay** (existing row `completed`, `request_hash` matches): return the cached response verbatim — no money moves.
  5. **In progress** (`status=in_progress`, fresh `locked_at`): return `409 REQUEST_IN_PROGRESS`. **Different `request_hash`:** `422 IDEMPOTENCY_KEY_REUSE`.
- **Stale-lock recovery:** an `in_progress` row whose `locked_at` is older than a short TTL (e.g. 90s) is reclaimable. If a crash happened between steps 1 and 3, at-most-once money **still holds** because the money move's safety rests on the §4 transaction-row **status guard**, not on the key+money being a single commit — re-driving the same `transaction_id` finds it already `completed` and no-ops.
- **Scope & expiry:** per user, TTL 24h, pruned by a scheduled `idempotency:prune`.

---

## 6. Service Layer

`app/Services/`

```php
class WalletService {
    // All amounts are integer minor units; idempotency handled in middleware before these run.
    // Each method creates a pending Transaction, then calls applyMovement().
    public function deposit(User $actor, int $amountMinor): Transaction;   // to_wallet = actor, from_wallet = null
    public function withdraw(User $actor, int $amountMinor): Transaction;  // from_wallet = actor, to_wallet = null
    public function transfer(User $actor, int $toUserId, int $amountMinor, bool $autoRetry): Transaction;

    // The locked money core (§4), reused by the initial attempt AND the scheduler retry. Idempotent on status.
    public function applyMovement(int $transactionId): void;
}

class IdempotencyService { public function begin(...); public function complete(...); public function replay(...); }

class PaymentRetryService {
    public function classify(Throwable $e): 'permanent'|'temporary';
    public function scheduleRetry(Transaction $tx): void; // sets retry_scheduled + next_retry_at
    public function markFailed(Transaction $tx): void;
    public function markCompleted(Transaction $tx): void;
}
```

Controllers are thin: FormRequest → service → Resource. (No `LedgerService` and no system/house wallet — those belonged to the removed ledger.)

**Validation (FormRequests):** `amount_minor` integer ≥ 1; `to_user_id` exists and **≠ self**; recipient wallet same currency; `Idempotency-Key` header present.

**Error responses** — uniform envelope `{"error": {"code": "...", "message": "..."}}`:

| Condition | HTTP | code |
|---|---|---|
| Validation failure (amount ≤ 0, missing field) | 422 | `VALIDATION_ERROR` |
| Insufficient funds / would go negative | 422 | `INSUFFICIENT_FUNDS` |
| Self-transfer or invalid recipient | 422 | `INVALID_RECIPIENT` |
| Recipient/wallet not found | 404 | `NOT_FOUND` |
| Missing idempotency key | 422 | `IDEMPOTENCY_KEY_REQUIRED` |
| Key reused with different payload | 422 | `IDEMPOTENCY_KEY_REUSE` |
| Duplicate request still in flight | 409 | `REQUEST_IN_PROGRESS` |
| Accessing another user's wallet/txn | 403 | `UNAUTHORIZED_WALLET` |
| Unauthenticated | 401 | `UNAUTHENTICATED` |
| Rate limited | 429 | `RATE_LIMITED` (+ `Retry-After`) |

Custom exceptions map centrally in `bootstrap/app.php` `withExceptions`.

---

## 7. API Endpoints (Sanctum bearer tokens)

| Method | Path | Auth | Request body → Response |
|---|---|---|---|
| POST | `/api/register` | public | `{name,email,password}` → `201 {user, token}` |
| POST | `/api/login` | public | `{email,password}` → `200 {token}` / `401` |
| POST | `/api/logout` | token | → `204` (revokes current token) |
| GET | `/api/wallet` | token | → `{id, balance_minor, currency}` (caller's own) |
| GET | `/api/wallet/transactions` | token | paginated transaction history (from `transactions`) |
| POST | `/api/wallet/deposit` | token + Idem-Key + `throttle:money` | `{amount_minor}` → `201 {transaction}` |
| POST | `/api/wallet/withdraw` | token + Idem-Key + `throttle:money` | `{amount_minor}` → `201 {transaction}` / `422` |
| POST | `/api/transfers` | token + Idem-Key + `throttle:money` | `{to_user_id, amount_minor, auto_retry?}` → `201 {transaction}` |
| GET | `/api/transfers/{uuid}` | token (policy) | → transaction status (for retry polling) |

Transaction response shape:
```json
{ "uuid":"...", "type":"transfer", "status":"completed",
  "amount_minor":50000, "currency":"INR",
  "auto_retry":true, "attempts":0, "created_at":"..." }
```
The source wallet is **always** derived from `auth()->user()` — never a client-supplied wallet id.

---

## 8. Authorization (Policies) & Rate Limiting

**Authorization:**
- Wallet routes resolve the wallet from `auth()->user()->wallet` — there is **no client-supplied source wallet id**, so cross-wallet debit is structurally impossible.
- `WalletPolicy::view/operate` → `$wallet->user_id === auth()->id()` as belt-and-suspenders (`$this->authorize(...)`).
- Recipient is `to_user_id`; the recipient wallet is validated (exists, same currency, not the caller's own).
- `GET /transfers/{uuid}` is policy-checked (`initiator_user_id` or a participant) so a user cannot read another's transaction by guessing the uuid.

**Rate limiting** (named limiters in `AppServiceProvider::boot`, backed by the `database` cache store):
```php
RateLimiter::for('money', fn($r) => Limit::perMinute(20)->by($r->user()->id));
RateLimiter::for('auth',  fn($r) => Limit::perMinute(5)->by($r->ip().'|'.$r->input('email')));
```
- `throttle:money` (20/min per user) on deposit/withdraw/transfer — runs **after** auth middleware.
- `throttle:auth` (5/min per IP+email) on login/register — keyed by IP+email so one NAT can't lock out everyone.
- Both return `429` + `Retry-After`.

---

## 9. Background Jobs & Notifications

Queue driver: `database`. After a transfer **commits**, dispatch via `DB::afterCommit()` (so jobs never fire on a rolled-back transfer):

- **`RecordAuditLogJob($transactionId, $action, $metadata)`** → writes `audit_logs`; idempotent via `UNIQUE(transaction_id, action)`.
- **`SendTransferNotificationJob($transactionId)`** → notifies sender + recipient (Laravel Notification, `database`/`log` channel); idempotent (no-op if already notified for that `(transaction_id, action)`).

Jobs are `ShouldQueue`, `$tries=3`, `backoff=[10,30,60]`; failures land in `failed_jobs`. **README must state** `php artisan queue:work` is required or these never execute.

---

## 10. Auto-Retry State Machine

### States
```
pending → processing → completed                            (terminal success)
                  │
                  ├─(temporary & auto_retry & attempts<3) → retry_scheduled ──(scheduler, next_retry_at<=now)──▶ processing (loop)
                  │
                  └─(permanent) OR (temporary & attempts==3) → failed        (terminal)
```

### Failure classification (`PaymentRetryService::classify`)
- **Permanent (never retried):** `INSUFFICIENT_FUNDS`, validation, auth, self-transfer, any balance-underflow DB error. → straight to `failed`.
- **Temporary (retryable):** deadlock (`SQLSTATE 40001`), lock-wait timeout, transient DB/connection error, injectable gateway timeout (`TemporaryGatewayException`).

### Scheduler
`routes/console.php`: `Schedule::command('payments:process-retries')->everyMinute()->withoutOverlapping();` (prod cron `* * * * * php artisan schedule:run`).

`ProcessPaymentRetries` selects due rows with `skipLocked` so overlapping ticks never grab the same row:
```php
Transaction::where('status','retry_scheduled')
    ->where('next_retry_at','<=',now())
    ->orderBy('next_retry_at')->limit(100)
    ->lockForUpdate()->skipLocked()
    ->get()->each(fn($tx) => RetryPaymentJob::dispatch($tx->id));
```

### Retry execution (`RetryPaymentJob` → `PaymentRetryService`)
```
$tx = Transaction::find($id);
if ($tx->status !== 'retry_scheduled') return;   // cheap pre-check; the real guard is inside applyMovement
$tx->increment('attempts');                      // bump attempt counter for this run
try {
  $walletService->applyMovement($tx->id);        // §4: locks tx row, re-checks status, money + status='completed' in ONE commit
  markCompleted($tx);  notify "payment went through";  audit 'transfer.retry.succeeded'
} catch (TemporaryException) {
  $tx->attempts >= $tx->max_attempts
    ? (markFailed($tx), notify "payment failed", audit)
    : scheduleRetry($tx);                         // next_retry_at = now + backoff(attempts) -> 1m,5m,15m
} catch (PermanentException) {
  markFailed($tx); notify; audit
}
```

### Why double-charging is impossible
1. Retries reuse the **same transaction row** and call the locked money core directly — **not** the HTTP idempotency response-replay path (which would replay a cached *failure* and never actually retry).
2. Inside `applyMovement`, the payment row is **`FOR UPDATE`-locked** and its `status` is re-checked **before** any balance change; the balance mutation and `status='completed'` commit in the **same transaction**. So a crash leaves the payment either fully applied-and-completed or fully rolled-back-and-still-`retry_scheduled` — never money-moved-but-not-recorded. A re-run of a `completed` payment is a guarded no-op. **The transaction status is the at-most-once guard** that the removed ledger `UNIQUE` constraint used to provide.
3. The scheduler uses `skipLocked` and the per-run status guard, so two schedulers/workers cannot both advance the same payment.
4. `attempts >= max_attempts (3)` caps retries; terminal notifications fire only on the guarded status **transition** and are idempotent by `(transaction_id, action)`.

---

## 11. Test Plan (every in-scope requirement → concrete proof)

Run against **real MySQL InnoDB** (not SQLite). Helper `assertConserved($before, $after, $movements)` asserts that for a transfer the sender dropped by exactly the amount, the receiver rose by exactly the amount, and **no wallet is negative** — used in every transfer test. `Carbon::setTestNow()` advances retry windows instantly. Injectable `PaymentGateway` returns a controllable temporary-failure flag.

| Req | Test |
|---|---|
| 1 Auth | register→token; login wrong password→401; protected route without token→401 |
| 2 Wallets | wallet auto-created **in the same transaction** as the user; `GET /wallet` returns own balance; `UNIQUE(user_id)` enforced |
| 3 Deposit/withdraw/transfer | happy paths adjust `balance_minor` correctly; a `transactions` row is written per op; transfer conserves total money (`assertConserved`); withdraw past balance → `INSUFFICIENT_FUNDS`, balance unchanged |
| 5 **Concurrency (headline)** | seed balance 100; fire **two parallel transfers of 100** (two processes / two uncommitted `FOR UPDATE` connections with a barrier) → exactly one succeeds, one `INSUFFICIENT_FUNDS`, final balance **0, never negative**. Plus A→B and B→A simultaneously both complete (no deadlock). **Asserted on MySQL.** |
| 6 **Idempotency (replay)** | same `Idempotency-Key` posted 5× (and **concurrently from two processes**) → **exactly one** money movement + **one** `transactions` row, identical cached response; in-flight duplicate→409; same key + different body→422 |
| 7 Authorization | user B cannot read/operate A's wallet→403; cannot transfer *from* B; cannot `GET /transfers/{uuid}` of A's txn→403 |
| 8 Rate limit | 21st money request in a minute→429 + `Retry-After`; 6th login→429 (verifies cache store is wired) |
| 9 Service/validation | unit: `WalletService` throws `InsufficientFundsException`; amount 0/negative→422; self-transfer→422; error envelope shape asserted |
| 10 Background jobs | `Queue::fake`/`Bus::fake`: `RecordAuditLogJob` + `SendTransferNotificationJob` dispatched **after commit**, **not** dispatched on rollback; one test **runs the real job** and asserts audit row + notification, and that a re-run does **not** duplicate (`UNIQUE(transaction_id, action)`) |
| 11 Auto-retry (no double-charge) | (a) temporary fail then success → after running `ProcessPaymentRetries` with advanced clock, `completed` + **single** success notification + **balances moved exactly once** (sender debited once, receiver credited once); (b) 3 temporary fails → `failed` after attempt 3 + failure notification, **balances unchanged**; (c) `INSUFFICIENT_FUNDS` → `failed` immediately, **zero** retries scheduled; (d) classifier unit test: permanent vs temporary; (e) **crash-safety:** call `applyMovement` twice on the same `completed` tx → second call is a no-op, balances unchanged |

---

## 12. 4-Hour Time-Boxed Build Sequence

| Min | Phase | Deliverable |
|---|---|---|
| 0–15 | **Scaffold** | `laravel new`; install Sanctum; `.env` MySQL + `QUEUE_CONNECTION=database` + `CACHE_STORE=database`; `queue:table`, `cache:table`, sanctum migrations; set connection isolation `READ COMMITTED` |
| 15–35 | **Migrations + models** | tables §3 incl. `CHECK(balance_minor>=0)`, `UNIQUE(user_id,key)`, `UNIQUE(transaction_id,action)`; money casts (no ledger / no system wallet) |
| 35–55 | **Auth** | register/login/logout; **user+wallet created in one transaction**; auth tests green (Req 1,2) |
| 55–95 | **WalletService core** | locked `applyMovement` (FOR UPDATE on tx row + wallets, ascending-id ordering, status guard, balance+status in one commit); deposit/withdraw/transfer; unit tests for balances + conservation (Req 3) |
| 95–125 | **Concurrency test (MySQL)** | parallel double-spend + deadlock-ordering + crash-safety (double-apply) tests (Req 5 + 11e). *Do this early — it validates the whole core.* |
| 125–155 | **Idempotency** | `IdempotencyService` + middleware + `UNIQUE(user_id,key)` gate + stale-lock recovery; concurrent same-key test (Req 6) |
| 155–180 | **API + authz + rate limit + errors** | routes, FormRequests, `WalletPolicy`, named limiters, central exception→JSON envelope (Req 7,8,9) |
| 180–205 | **Queue jobs** | audit + notification, `afterCommit` dispatch, idempotent; `Bus::fake` + real-job test (Req 10) |
| 205–235 | **Auto-retry** | status machine, `next_retry_at`, `ProcessPaymentRetries` (`skipLocked`), `RetryPaymentJob`, classifier, success/fail notifications, no-double-charge test with `setTestNow` (Req 11) |
| 235–240 | **README** | run `migrate`, `queue:work`, `schedule:work`, curl examples, design rationale, **deposit funding-source assumption** |

**Stretch / cut line.** Cut in this order: optional frontend → real mail/SMS channels (keep `database`/`log`) → exponential-backoff niceties (keep fixed-delay) → idempotency prune scheduler (mention only). **Never cut:** the locked balance-mutation core, the concurrency test, idempotency, the no-double-charge retry test.

---

## 13. Risks & Mitigations + Requirement-Coverage Checklist

### Top risks → mitigations
1. **Idempotency atomicity** (an uncommitted `in_progress` row can't gate a concurrent duplicate) → commit the `in_progress` key **first**; the `UNIQUE(user_id,key)` constraint is the gate; money safety rests on the §4 status guard; stale-lock recovery via `locked_at` TTL. Concurrent same-key test proves one movement.
2. **Retry double-charge without the ledger backstop** → `applyMovement` re-checks `status` under the tx-row `FOR UPDATE` lock and commits money + `status='completed'` atomically, so a re-run of a finished payment no-ops. Covered by the crash-safety test (11e).
3. **Concurrency test on SQLite** (lockForUpdate no-op) → run on **MySQL InnoDB**; de-dupe lock set; reject self-transfer before locking.
4. **Jobs/scheduler need OS processes** → README mandates `queue:work` + `schedule:work`/cron; at least one test runs the real job/command, not just `Queue::fake`.
5. **DB underflow misclassified as temporary → retry loop** → app-level funds check throws permanent `INSUFFICIENT_FUNDS` first; any underflow DB error mapped permanent.
6. **Double-notify / double-audit on retry** → idempotent jobs keyed by `(transaction_id, action)`; `UNIQUE(transaction_id, action)`; notify only on guarded status transition.
7. **Limiter/cache_locks need a store** → `CACHE_STORE=database` + `cache:table`; 429 verified by test.
8. **No reconciliation safety net** (consequence of removing req 4) → because balance is the sole system of record, every balance mutation **must** go through the locked `applyMovement` path; no controller or job may write `balance_minor` directly. Enforce by keeping the column mutation in one service method and asserting conservation in tests.

### Requirement-coverage checklist
| Req | Where handled |
|---|---|
| 1 Registration/login + token auth | §2 Sanctum, §7 `/register` `/login` `/logout`, §8 auth limiter, §11 test 1 |
| 2 Wallets store balance per user | §3 `wallets` (UNIQUE user_id, `balance_minor`), §12 user+wallet atomic, §11 test 2 |
| 3 Deposit/withdraw/transfer | §6 `WalletService`, §7 endpoints, §11 test 3 |
| ~~4 Full ledger traceability~~ | **Removed from scope.** Basic history retained via `transactions` + `GET /wallet/transactions`; no double-entry ledger or reconciliation. |
| 5 Concurrency / no double-spend | §4 `FOR UPDATE` + ascending-id ordering + de-dupe, §11 headline test (MySQL) |
| 6 Idempotency | §5 `UNIQUE(user_id,key)` gate + replay/409/422 + stale-lock, §11 test 6 |
| 7 Authorization (own wallet) | §8 wallet from `auth()->user()` + `WalletPolicy` + txn policy, §11 test 7 |
| 8 Rate limiting | §8 `throttle:money` 20/min + `throttle:auth` 5/min, §11 test 8 |
| 9 Clean service layer + validation + errors | §6 services/FormRequests/error table + central handler, §11 test 9 |
| 10 Background audit + notification | §9 `afterCommit` queued jobs, idempotent, §11 test 10 |
| 11 Auto-retry (max 3, temporary only, notify) | §10 state machine + scheduler + classifier + atomic status guard, §11 test 11 |
