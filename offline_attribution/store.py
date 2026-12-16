from __future__ import annotations

import hashlib
import json
import sqlite3
import threading
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

from .engine import EventValidationError, canonical_json, normalize_event, replay
from .shards import ShardState


class EventKeyConflict(ValueError):
    pass


class AttributionStore:
    def __init__(self, path: str | Path):
        self.path = Path(path)
        if str(self.path) != ":memory:":
            self.path.parent.mkdir(parents=True, exist_ok=True)
        self._lock = threading.RLock()
        self._connection = sqlite3.connect(
            str(self.path), timeout=10, check_same_thread=False, isolation_level=None
        )
        self._connection.row_factory = sqlite3.Row
        self._connection.execute("PRAGMA foreign_keys = ON")
        self._connection.execute("PRAGMA busy_timeout = 10000")
        self._create_schema()

    def close(self) -> None:
        with self._lock:
            self._connection.close()

    def _create_schema(self) -> None:
        if str(self.path) != ":memory:":
            self._connection.execute("PRAGMA journal_mode = WAL")
        self._connection.executescript(
            """
            CREATE TABLE IF NOT EXISTS attribution_events (
                sequence INTEGER PRIMARY KEY AUTOINCREMENT,
                event_key TEXT NOT NULL UNIQUE,
                event_id INTEGER NOT NULL,
                event_type TEXT NOT NULL,
                order_id TEXT,
                click_id TEXT,
                occurred_at TEXT NOT NULL,
                event_hash TEXT NOT NULL,
                payload_json TEXT NOT NULL,
                received_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS attribution_events_replay_idx
                ON attribution_events(event_id, occurred_at, event_key);
            CREATE INDEX IF NOT EXISTS attribution_events_order_idx
                ON attribution_events(event_id, order_id);
            CREATE INDEX IF NOT EXISTS attribution_events_click_idx
                ON attribution_events(event_id, click_id);
            CREATE TABLE IF NOT EXISTS attribution_projection (
                event_id INTEGER PRIMARY KEY,
                snapshot_json TEXT NOT NULL
            );
            CREATE TRIGGER IF NOT EXISTS attribution_events_no_update
            BEFORE UPDATE ON attribution_events
            BEGIN
                SELECT RAISE(ABORT, 'attribution_events is append-only');
            END;
            CREATE TRIGGER IF NOT EXISTS attribution_events_no_delete
            BEFORE DELETE ON attribution_events
            BEGIN
                SELECT RAISE(ABORT, 'attribution_events is append-only');
            END;
            """
        )

    def append(self, source_event: dict[str, Any]) -> dict[str, Any]:
        event_id = int(source_event.get("event_id", 0))
        if event_id <= 0:
            raise EventValidationError("event_id must be a positive integer.")
        event = normalize_event(source_event, event_id)
        payload_json = canonical_json(event)
        payload_hash = hashlib.sha256(payload_json.encode("utf-8")).hexdigest()

        with self._lock:
            connection = self._connection
            connection.execute("BEGIN IMMEDIATE")
            try:
                existing = connection.execute(
                    "SELECT event_hash FROM attribution_events WHERE event_key = ?",
                    (event["event_key"],),
                ).fetchone()

                inserted = existing is None
                if existing and existing["event_hash"] != payload_hash:
                    raise EventKeyConflict(
                        f"Event key '{event['event_key']}' was already used with a different payload."
                    )

                if inserted:
                    connection.execute(
                        """
                        INSERT INTO attribution_events (
                            event_key, event_id, event_type, order_id, click_id,
                            occurred_at, event_hash, payload_json, received_at
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                        """,
                        (
                            event["event_key"],
                            event_id,
                            event["type"],
                            event.get("order_id"),
                            event.get("click_id"),
                            event["occurred_at"],
                            payload_hash,
                            payload_json,
                            datetime.now(timezone.utc).isoformat(),
                        ),
                    )

                snapshot = self._replay_locked(event_id)
                canonical = canonical_json(snapshot)
                connection.execute(
                    """
                    INSERT INTO attribution_projection (event_id, snapshot_json)
                    VALUES (?, ?)
                    ON CONFLICT(event_id) DO UPDATE SET snapshot_json = excluded.snapshot_json
                    """,
                    (event_id, canonical),
                )
                connection.execute("COMMIT")
            except Exception:
                connection.execute("ROLLBACK")
                raise

        return {
            "inserted": inserted,
            "snapshot": snapshot,
            "canonical_json": canonical,
        }

    def rebuild(self, event_id: int) -> dict[str, Any]:
        with self._lock:
            self._connection.execute("BEGIN IMMEDIATE")
            try:
                snapshot = self._replay_locked(event_id)
                canonical = canonical_json(snapshot)
                self._connection.execute(
                    """
                    INSERT INTO attribution_projection (event_id, snapshot_json)
                    VALUES (?, ?)
                    ON CONFLICT(event_id) DO UPDATE SET snapshot_json = excluded.snapshot_json
                    """,
                    (event_id, canonical),
                )
                self._connection.execute("COMMIT")
            except Exception:
                self._connection.execute("ROLLBACK")
                raise
        return {"snapshot": snapshot, "canonical_json": canonical}

    def events(self, event_id: int) -> list[dict[str, Any]]:
        with self._lock:
            rows = self._connection.execute(
                """
                SELECT sequence, event_key, event_id, event_type, order_id, click_id, occurred_at, payload_json
                FROM attribution_events
                WHERE event_id = ?
                ORDER BY sequence
                """,
                (event_id,),
            ).fetchall()
        return [
            {
                "sequence": row["sequence"],
                "event_key": row["event_key"],
                "event_id": row["event_id"],
                "type": row["event_type"],
                "order_id": row["order_id"],
                "click_id": row["click_id"],
                "occurred_at": row["occurred_at"],
                "payload": json.loads(row["payload_json"]),
            }
            for row in rows
        ]

    def snapshot(self, event_id: int) -> dict[str, Any]:
        with self._lock:
            row = self._connection.execute(
                "SELECT snapshot_json FROM attribution_projection WHERE event_id = ?",
                (event_id,),
            ).fetchone()
            if row:
                return json.loads(row["snapshot_json"])
            return self.rebuild(event_id)["snapshot"]

    def _replay_locked(self, event_id: int) -> dict[str, Any]:
        rows = self._connection.execute(
            "SELECT payload_json FROM attribution_events WHERE event_id = ? ORDER BY sequence",
            (event_id,),
        ).fetchall()
        events = [json.loads(row["payload_json"]) for row in rows]
        try:
            return replay(event_id, events)
        except EventValidationError:
            raise


def merge_partitioned_logs(event_id: int, partition_paths: list[str | Path]) -> dict[str, Any]:
    """Merge independent SQLite writer logs into one canonical replay."""
    merged = ShardState.empty(event_id)

    for path in partition_paths:
        connection = sqlite3.connect(str(path), timeout=10)
        try:
            rows = connection.execute(
                "SELECT payload_json FROM attribution_events WHERE event_id = ?",
                (event_id,),
            ).fetchall()
            partition = ShardState.from_events(
                event_id,
                [json.loads(row[0]) for row in rows],
            )
            merged = merged.merge(partition)
        finally:
            connection.close()

    snapshot = replay(event_id, merged.events())
    return {
        "snapshot": snapshot,
        "canonical_json": canonical_json(snapshot),
        "shard_state": merged,
        "shard_state_bytes": merged.canonical_bytes(),
    }
