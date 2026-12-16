# Offline attribution demo

This is the desktop-runnable proof for the attribution engine. It uses Python's standard library and SQLite: no PHP, Composer, PostgreSQL, package installation, Internet access, or accounts are needed.

The credit rule gives equal shares to a visitor's clicks before an order. A late click can take credit from an earlier touch. Refunds are apportioned over original click credit in exact cents, and cancellations claw back the unrefunded balance.

SQLite serializes writers to each database file. The concurrency test starts independent writer processes against separate partition files. Each shard is an immutable event-key map whose merge is commutative, associative, and idempotent. After each parallel write batch, it compares incremental merged state with full replay; canonical bytes must match regardless of partition order.

## See it

From the repository root, run:

```sh
python3 -m offline_attribution.server
```

Open `http://127.0.0.1:8000` in the desktop's Chrome. Select “Load demo stream” to see a refund before its order, a late click that changes its credit split, a cancellation, and a duplicate click. The page shows exact-cent credit and clawback totals, append order, and canonical replay JSON.

The SQLite database is created at `offline_attribution/data/events.sqlite3`. Events are append-only and keyed for idempotent retries. Use “Replay full log” to rebuild the projection. To run the deterministic checks:

```sh
python3 -m unittest discover -s offline_attribution/tests
```

## Scope

The Laravel/PHP application remains in the repository as a legacy reference scaffold. The desktop attribution deliverable is Python + SQLite and does not depend on it.
