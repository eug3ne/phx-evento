from __future__ import annotations

import multiprocessing
import random
import sqlite3
import tempfile
import unittest
from pathlib import Path

from offline_attribution.engine import EventValidationError, canonical_json, replay
from offline_attribution.money import from_minor_units, to_minor_units
from offline_attribution.store import AttributionStore, merge_partitioned_logs


ORDER = {
    "event_key": "order:order-1:event-7",
    "event_id": 7,
    "type": "order",
    "occurred_at": "2026-03-02T10:00:00Z",
    "order_id": "order-1",
    "click_id": "click-1",
    "currency": "AUD",
    "gross_minor": 1001,
    "before_additions_minor": 900,
    "tax_minor": 51,
    "fee_minor": 50,
    "products_sold": 2,
    "attendees_registered": 2,
}

REFUND = {
    "event_key": "refund:refund-1:event-7",
    "event_id": 7,
    "type": "refund",
    "occurred_at": "2026-03-04T10:00:00Z",
    "order_id": "order-1",
    "currency": "AUD",
    "amount_minor": 333,
}

CLICK = {
    "event_key": "click:click-1:event-7",
    "event_id": 7,
    "type": "click",
    "occurred_at": "2026-03-01T10:00:00Z",
    "click_id": "click-1",
    "attribution": {
        "utm_source": "newsletter",
        "utm_medium": "email",
        "utm_campaign": "march",
    },
}

ORDER_2 = {
    "event_key": "order:order-2:event-7",
    "event_id": 7,
    "type": "order",
    "occurred_at": "2026-03-05T10:00:00Z",
    "order_id": "order-2",
    "click_id": "click-2",
    "currency": "AUD",
    "gross_minor": 2000,
    "products_sold": 1,
    "attendees_registered": 1,
}

CLICK_2 = {
    "event_key": "click:click-2:event-7",
    "event_id": 7,
    "type": "click",
    "occurred_at": "2026-03-04T10:00:00Z",
    "click_id": "click-2",
    "attribution": {"utm_source": "organic"},
}


def _write_partition(path: str, events: list[dict]) -> None:
    store = AttributionStore(path)
    try:
        for event in events:
            store.append(event)
    finally:
        store.close()


class MoneyTests(unittest.TestCase):
    def test_minor_unit_conversion_is_exact(self) -> None:
        self.assertEqual(1001, to_minor_units("10.01"))
        self.assertEqual(-5, to_minor_units("-0.05"))
        self.assertEqual("10.01", from_minor_units(1001))
        with self.assertRaises(ValueError):
            to_minor_units("1.001")


class ReplayTests(unittest.TestCase):
    def test_late_click_refund_before_order_and_duplicate_delivery(self) -> None:
        arrivals = [REFUND, ORDER, CLICK, CLICK]
        log: list[dict] = []
        latest = None
        for event in arrivals:
            log.append(event)
            latest = replay(7, log)

        full = replay(7, [CLICK, ORDER, REFUND])
        self.assertEqual(canonical_json(full), canonical_json(latest))
        self.assertEqual(1001, full["totals"]["sales_total_gross_minor"])
        self.assertEqual(333, full["totals"]["total_refunded_minor"])
        self.assertEqual(1, full["totals"]["clicks"])
        group = next(iter(full["attribution"].values()))
        self.assertEqual("newsletter", group["utm_source"])
        self.assertEqual(1, group["orders_count"])

    def test_random_permutations_produce_byte_identical_snapshots(self) -> None:
        expected = canonical_json(replay(7, [ORDER, REFUND, CLICK]))
        randomizer = random.Random(20261216)
        for _ in range(500):
            events = [ORDER, REFUND, CLICK]
            randomizer.shuffle(events)
            self.assertEqual(expected, canonical_json(replay(7, events)))

    def test_over_refund_is_rejected(self) -> None:
        refund = {**REFUND, "amount_minor": 1002}
        with self.assertRaises(EventValidationError):
            replay(7, [ORDER, refund])

    def test_same_event_key_cannot_have_a_different_payload(self) -> None:
        other_click = {**CLICK, "click_id": "different-click"}
        with self.assertRaises(EventValidationError):
            replay(7, [CLICK, other_click])


class AppendOnlyStoreTests(unittest.TestCase):
    def test_duplicate_append_is_idempotent_and_log_rejects_mutation(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            store = AttributionStore(Path(directory) / "events.sqlite3")
            first = store.append(ORDER)
            duplicate = store.append(ORDER)
            store.append(REFUND)
            store.append(CLICK)

            self.assertTrue(first["inserted"])
            self.assertFalse(duplicate["inserted"])
            self.assertEqual(3, len(store.events(7)))
            self.assertEqual(
                canonical_json(replay(7, [ORDER, REFUND, CLICK])),
                canonical_json(store.snapshot(7)),
            )
            with self.assertRaises(sqlite3.IntegrityError):
                store._connection.execute("DELETE FROM attribution_events")
            store.close()

    def test_parallel_partition_writers_merge_to_identical_canonical_json(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            partitions = {
                Path(directory) / "writer-a.sqlite3": [REFUND, ORDER],
                Path(directory) / "writer-b.sqlite3": [CLICK, ORDER_2],
                Path(directory) / "writer-c.sqlite3": [CLICK_2, CLICK],
            }
            context = multiprocessing.get_context("spawn")
            writers = [
                context.Process(target=_write_partition, args=(str(path), events))
                for path, events in partitions.items()
            ]

            for writer in writers:
                writer.start()
            for writer in writers:
                writer.join(timeout=30)
                if writer.is_alive():
                    writer.terminate()
                    writer.join()
                self.assertEqual(0, writer.exitcode)

            partition_paths = list(partitions)
            forward = merge_partitioned_logs(7, partition_paths)
            reverse = merge_partitioned_logs(7, list(reversed(partition_paths)))
            expected = replay(7, [REFUND, ORDER, CLICK, ORDER_2, CLICK_2])

            self.assertEqual(canonical_json(expected), forward["canonical_json"])
            self.assertEqual(forward["canonical_json"], reverse["canonical_json"])
            self.assertEqual(3001, forward["snapshot"]["totals"]["sales_total_gross_minor"])
            self.assertEqual(333, forward["snapshot"]["totals"]["total_refunded_minor"])
            self.assertEqual(2, forward["snapshot"]["totals"]["clicks"])


if __name__ == "__main__":
    unittest.main()
