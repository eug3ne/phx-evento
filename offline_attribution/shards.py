from __future__ import annotations

import json
from dataclasses import dataclass
from typing import Any

from .engine import canonical_json, normalize_event


@dataclass(frozen=True)
class ShardState:
    """Immutable event-key set. Merge is union, so it is C/A/I."""

    event_id: int
    entries: tuple[tuple[str, str], ...] = ()

    @classmethod
    def empty(cls, event_id: int) -> "ShardState":
        return cls(event_id=event_id)

    @classmethod
    def from_events(cls, event_id: int, events: list[dict[str, Any]]) -> "ShardState":
        values: dict[str, str] = {}
        for source_event in events:
            event = normalize_event(source_event, event_id)
            key = event["event_key"]
            payload = canonical_json(event)
            if key in values and values[key] != payload:
                raise ValueError(f"Conflicting shard payloads use event key '{key}'.")
            values[key] = payload
        return cls(event_id, tuple(sorted(values.items())))

    def merge(self, other: "ShardState") -> "ShardState":
        if self.event_id != other.event_id:
            raise ValueError("Shard states for different events cannot be merged.")

        merged = dict(self.entries)
        for key, payload in other.entries:
            if key in merged and merged[key] != payload:
                raise ValueError(f"Conflicting shard payloads use event key '{key}'.")
            merged[key] = payload
        return ShardState(self.event_id, tuple(sorted(merged.items())))

    def events(self) -> list[dict[str, Any]]:
        return [json.loads(payload) for _, payload in self.entries]

    def canonical_bytes(self) -> bytes:
        value = {
            "event_id": self.event_id,
            "events": {key: json.loads(payload) for key, payload in self.entries},
        }
        return json.dumps(
            value,
            ensure_ascii=False,
            sort_keys=True,
            separators=(",", ":"),
        ).encode("utf-8")
