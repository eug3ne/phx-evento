# Offline attribution demo

This is the desktop-runnable proof for the attribution engine. It uses only Python's standard library and SQLite: no PHP, Composer, PostgreSQL, package installation, network access, or accounts are needed.


SQLite serializes writers to each database file. The concurrency test starts independent writer processes against separate partition files. After each parallel write batch, it compares the incremental merged result with a full replay of all partition logs. The canonical JSON must match regardless of partition merge order.

## See it

From the repository root, run:

```sh
python3 -m offline_attribution.server
```

Open `http://127.0.0.1:8000` in the desktop's Chrome. Select “Load demo stream” to append a refund before its order, then a late click, then a duplicate click. The page shows the exact-cent projection, append order, campaign attribution, and canonical replay JSON.

The SQLite database is created at `offline_attribution/data/events.sqlite3`. Events are append-only and keyed for idempotent retries. Use “Replay full log” to rebuild the projection. To run the deterministic checks:

```sh
python3 -m unittest discover -s offline_attribution/tests
```
## Disclaimer
The Laravel/PHP application remains in the repository as a legacy reference scaffold.
The desktop attribution deliverable is Python + SQLite and does not depend on it.
